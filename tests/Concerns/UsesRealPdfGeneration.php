<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2026. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace Tests\Concerns;

use Beganovich\Snappdf\Snappdf;

/**
 * Opt out of PDF_GENERATOR=simulator for tests that require real HTML→PDF output.
 *
 * Set PDF_GENERATOR_REAL in CI (default snappdf; run vendor/bin/snappdf download).
 * ZUGFeRD PDF/XML merge tests that build PDFs via FPDF or ZugferdPdfMerger directly
 * do not need this trait.
 */
trait UsesRealPdfGeneration
{
    protected function useRealPdfGeneration(?string $binary = null): void
    {
        config(['ninja.pdf_generator' => $binary ? 'snappdf' : config('ninja.pdf_generator_real')]);
        if (PHP_OS_FAMILY === 'Windows') {
            if ($binary) {
                config(['ninja.snappdf_chromium_path' => $binary]);
            }
            return;
        }

        // Snappdf starts a separate browser that cannot see Laravel's HTTP fakes.
        $binary ??= config('ninja.snappdf_chromium_path') ?: (new Snappdf())->getChromiumPath();
        $launcher = tempnam(sys_get_temp_dir(), 'ninja-chrome-');
        $this->beforeApplicationDestroyed(static fn () => unlink($launcher));
        file_put_contents($launcher, "#!/bin/sh\nexec ".escapeshellarg($binary)
            .' --disable-background-networking --disable-component-update --no-proxy-server'
            .' --host-resolver-rules="MAP * ~NOTFOUND" "$@"'."\n");
        chmod($launcher, 0700);
        config(['ninja.snappdf_chromium_path' => $launcher]);
    }
}
