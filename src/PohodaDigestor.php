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
    private ModuleRunner $moduleRunner;
    private DigestRenderer $renderer;

    /**
     * @param string               $subject      Digest title
     * @param array<string, mixed> $pohodaConfig Pohoda connection config
     */
    public function __construct(string $subject, array $pohodaConfig = [])
    {
        $this->subject = $subject;
        $dataProvider = new PohodaDataProvider($pohodaConfig);
        $this->moduleRunner = new ModuleRunner($dataProvider);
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

        $digestData = $this->moduleRunner->run($period);

        return $this->renderer->render($digestData, $format);
    }

    /**
     * Run the full digest pipeline: generate, save to file, send by email.
     *
     * @param \DatePeriod $period Time period
     */
    public function run(\DatePeriod $period): void
    {
        $format = \Ease\Shared::cfg('OUTPUT_FORMAT', 'html');
        $output = $this->generate($period, $format);

        // Save to file
        $saveTo = \Ease\Shared::cfg('DIGEST_SAVETO', \Ease\Shared::cfg('RESULT_FILE', ''));

        if ($saveTo) {
            $ext = match ($format) {
                'md' => '.md',
                'pdf' => '.pdf',
                default => '.html',
            };

            $filename = str_ends_with($saveTo, $ext) ? $saveTo : $saveTo.$ext;
            file_put_contents($filename, $output);
            \Ease\Shared::logger()->addToLog(sprintf(_('Saved to %s'), $filename), 'success');
        }

        // Send email (always as HTML for email clients)
        $emailTo = \Ease\Shared::cfg('DIGEST_MAILTO', \Ease\Shared::cfg('EASE_MAILTO', ''));

        if ($emailTo) {
            $emailHtml = ($format === 'html')
                ? $output
                : $this->generate($period, 'html');

            $this->sendEmail($emailTo, $emailHtml);
        }
    }

    /**
     * Send digest by email via Symfony Mailer.
     *
     * @param string $emailTo  Recipient address(es)
     * @param string $htmlBody Full HTML document
     */
    private function sendEmail(string $emailTo, string $htmlBody): void
    {
        try {
            $mailer = new Mailer($emailTo, $this->subject);
            $mailer->setHtmlContent($htmlBody);
            $mailer->send();
        } catch (\Throwable $e) {
            \Ease\Shared::logger()->addToLog(
                sprintf(_('Email sending failed: %s'), $e->getMessage()),
                'warning',
            );
        }
    }
}
