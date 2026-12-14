<?php

declare(strict_types=1);

/**
 * This file is part of the AbraFlexi-Digest package
 *
 * https://github.com/VitexSoftware/Pohoda-Digest/
 *
 * (c) Vítězslav Dvořák <http://vitexsoftware.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace VitexSoftware\PohodaDigest;

use VitexSoftware\DigestModules\Core\ModuleCatalog;
use VitexSoftware\DigestModules\Core\ModuleRunner;
use VitexSoftware\DigestRenderer\DigestRenderer;
use VitexSoftware\PohodaDigest\DataProvider\PohodaDataProvider;

/**
 * Pohoda Digestor using modular architecture.
 *
 * Collects data via digest-modules (PohodaDataProvider),
 * renders via DigestRenderer (Markdown → HTML/PDF).
 *
 * Supports OUTPUT_FORMAT env: md (default), html, pdf.
 *
 * @author Vítězslav Dvořák <info@vitexsoftware.cz>
 */
class PohodaDigestor
{
    private string $subject;
    private PohodaDataProvider $dataProvider;
    private ModuleRunner $moduleRunner;
    private DigestRenderer $renderer;

    /**
     * @var array<string, mixed> Data collected by the last generate() call
     */
    private array $digestData = [];

    /**
     * @param string               $subject      Digest title
     * @param array<string, mixed> $pohodaConfig Pohoda connection config
     */
    public function __construct(string $subject, array $pohodaConfig = [])
    {
        $this->subject = $subject;
        $this->dataProvider = new PohodaDataProvider($pohodaConfig);
        $this->moduleRunner = new ModuleRunner($this->dataProvider);
        $this->renderer = new DigestRenderer();
    }

    /**
     * Register the modules available for the period, limited by DIGEST_MODULES (comma separated, empty = all).
     *
     * @param string $periodType daily|weekly|monthly|yearly|alltime
     */
    public function registerModules(string $periodType = 'daily'): self
    {
        $available = ModuleCatalog::forPeriod($periodType);
        $selection = (string) \Ease\Shared::cfg('DIGEST_MODULES', '');

        if ($selection === '') {
            // Legacy name of the option
            $selection = (string) \Ease\Shared::cfg('MODULES', '');
        }

        foreach (ModuleCatalog::unknown($available, $selection) as $unknown) {
            \Ease\Shared::logger()->addToLog(static::class, sprintf('Unknown digest module "%s" ignored', $unknown), 'warning');
        }

        foreach (ModuleCatalog::filter($available, $selection) as $key => $class) {
            $this->moduleRunner->addModule($key, $class);
        }

        return $this;
    }

    /**
     * Register a single additional module.
     */
    public function addModule(string $moduleKey, string $moduleClass): self
    {
        $this->moduleRunner->addModule($moduleKey, $moduleClass);

        return $this;
    }

    /**
     * Generate digest output.
     *
     * @param \DatePeriod $period Time period
     * @param null|string $format Output format (null = read OUTPUT_FORMAT env, fallback 'html')
     *
     * @return string Rendered output
     */
    public function generate(\DatePeriod $period, ?string $format = null): string
    {
        $format ??= \Ease\Shared::cfg('OUTPUT_FORMAT', 'html');
        $this->renderer->setItemLimit((int) \Ease\Shared::cfg('DIGEST_ITEMS_LIMIT', 0));

        if ($format === 'html' || $format === 'pdf') {
            $theme = \Ease\Shared::cfg('THEME', 'bootstrap');
            $this->renderer->setTheme($theme);
        }

        $this->digestData = $this->moduleRunner->run($period);

        return $this->renderer->render($this->digestData, $format);
    }

    /**
     * Run the full digest pipeline: generate, save to file, send by email, write report.
     *
     * DIGEST_SAVETO is the rendered digest, RESULT_FILE ending with ".json" is
     * the MultiFlexi report. Any other RESULT_FILE is used for the digest when
     * DIGEST_SAVETO is not set.
     *
     * @param \DatePeriod $period Time period
     */
    public function run(\DatePeriod $period): void
    {
        $format = \Ease\Shared::cfg('OUTPUT_FORMAT', 'html');
        $output = $this->generate($period, $format);
        $modules = $this->digestData['modules'] ?? [];
        $fetchErrors = \count($this->dataProvider->getFetchErrors());

        $resultFile = (string) \Ease\Shared::cfg('RESULT_FILE', '');
        $reportFile = str_ends_with($resultFile, '.json') ? $resultFile : '';
        $saveTo = (string) \Ease\Shared::cfg('DIGEST_SAVETO', '');

        if ($saveTo === '' && $reportFile === '') {
            $saveTo = $resultFile;
        }

        $digestFile = '';
        $saveFailed = false;

        // Save to file
        if ($saveTo !== '') {
            $ext = match ($format) {
                'md' => '.md',
                'pdf' => '.pdf',
                'json' => '.json',
                default => '.html',
            };

            $filename = str_ends_with($saveTo, $ext) ? $saveTo : $saveTo.$ext;

            if (file_put_contents($filename, $output) === false) {
                $saveFailed = true;
                \Ease\Shared::logger()->addToLog(sprintf(_('Cannot save to %s'), $filename), 'error');
            } else {
                $digestFile = $filename;
                \Ease\Shared::logger()->addToLog(sprintf(_('Saved to %s'), $filename), 'success');
            }
        }

        // Send email (always as HTML for email clients)
        $emailTo = \Ease\Shared::cfg('DIGEST_MAILTO', \Ease\Shared::cfg('EASE_MAILTO', ''));
        $emailSent = null;

        if ($emailTo) {
            $emailHtml = ($format === 'html')
                ? $output
                : $this->generate($period, 'html');

            $emailSent = $this->sendEmail($emailTo, $emailHtml);
        }

        if ($reportFile !== '' && $reportFile !== $digestFile) {
            $this->writeReport($reportFile, $period, $modules, $digestFile, $saveFailed, $emailSent, $fetchErrors);
        }
    }

    /**
     * Write MultiFlexi JSON report of the run.
     *
     * @see https://multiflexi.eu/schema/report.json
     *
     * @param string               $reportFile Report destination
     * @param \DatePeriod          $period     Time period
     * @param array<string, mixed> $modules    Results of the digest modules
     * @param string               $digestFile Saved digest ('' = none)
     * @param bool                 $saveFailed Digest could not be saved
     * @param null|bool            $emailSent  Email result (null = not requested)
     * @param int                  $fetchErrors Count of failed mServer reads
     */
    private function writeReport(string $reportFile, \DatePeriod $period, array $modules, string $digestFile, bool $saveFailed, ?bool $emailSent, int $fetchErrors): void
    {
        $failed = array_keys(array_filter($modules, static fn (array $module): bool => ($module['success'] ?? true) === false));

        if ($saveFailed || ($modules !== [] && \count($failed) === \count($modules))) {
            $status = 'error';
        } elseif ($failed !== [] || $fetchErrors > 0 || $emailSent === false) {
            $status = 'warning';
        } else {
            $status = 'success';
        }

        $message = sprintf(
            _('Digest for period %s - %s generated'),
            $period->getStartDate()->format('Y-m-d'),
            $period->getEndDate()->format('Y-m-d'),
        );

        if ($failed !== []) {
            $message .= '; '.sprintf(_('failed modules: %s'), implode(', ', $failed));
        }

        if ($fetchErrors > 0) {
            $message .= '; '.sprintf(_('data may be incomplete, mServer read errors: %d'), $fetchErrors);
        }

        $metrics = [
            'modules_total' => \count($modules),
            'modules_failed' => \count($failed),
            'fetch_errors' => $fetchErrors,
        ];

        if ($emailSent !== null) {
            $metrics['email_sent'] = (int) $emailSent;
        }

        $report = [
            'producer' => \defined('EASE_APPNAME') ? \EASE_APPNAME : 'pohoda-digest',
            'status' => $status,
            'timestamp' => (new \DateTime())->format(\DateTimeInterface::ATOM),
            'message' => $message,
            'artifacts' => $digestFile === '' ? new \stdClass() : ['digest' => [$digestFile]],
            'metrics' => $metrics,
        ];

        $json = json_encode($report, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);

        if (file_put_contents($reportFile, $json) === false) {
            \Ease\Shared::logger()->addToLog(sprintf(_('Cannot save to %s'), $reportFile), 'error');
        } else {
            \Ease\Shared::logger()->addToLog(sprintf(_('Saved to %s'), $reportFile), 'success');
        }
    }

    /**
     * Send digest by email via Symfony Mailer.
     *
     * @param string $emailTo  Recipient address(es)
     * @param string $htmlBody Full HTML document
     *
     * @return bool Message was sent
     */
    private function sendEmail(string $emailTo, string $htmlBody): bool
    {
        try {
            $mailer = new Mailer($emailTo, $this->subject);
            $mailer->setHtmlContent($htmlBody);

            return (bool) $mailer->send();
        } catch (\Throwable $e) {
            \Ease\Shared::logger()->addToLog(
                sprintf(_('Email sending failed: %s'), $e->getMessage()),
                'warning',
            );

            return false;
        }
    }
}
