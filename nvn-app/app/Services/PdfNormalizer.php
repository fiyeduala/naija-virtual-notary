<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

/**
 * Rewrites a modern PDF into one FPDI's free parser can open.
 *
 * FPDI understands PDF 1.4. Since 1.5 the cross-reference table may be stored
 * as a compressed stream and objects may be packed into object streams, and the
 * bundled parser refuses both — which is why an ordinary document exported by
 * Word or Google Docs arrives and cannot be sealed. The paid FPDI PDF-Parser
 * reads them; so, free of charge, does either of two command line tools that
 * most servers already carry.
 *
 * Neither is required. Where neither exists the caller refuses the document
 * with an explanation, which is the honest outcome — better than a stack trace
 * in front of a notary who is mid-session with a client waiting.
 *
 * What comes back is a NEW file in the system temp directory. The client's
 * upload is never modified: it is the thing the whole evidence trail hangs off,
 * and rewriting it to make our own sealing easier would be quietly destroying
 * the record to save ourselves a step. The caller deletes the copy afterwards.
 */
class PdfNormalizer
{
    /** Resolved once per process — probing costs a process launch each time. */
    private static ?string $tool = null;
    private static bool $probed = false;

    /**
     * A path to an importable copy, or null if this server cannot make one.
     */
    public function normalize(string $path): ?string
    {
        return $this->rewrite($path, false);
    }

    /**
     * A copy with everything typed or drawn ON the page merged INTO it.
     *
     * A PDF filled in with a PDF app — form fields typed into, text boxes,
     * stamps, ink, highlights — keeps that work as annotations: a layer on top
     * of the page, not part of it. A viewer draws the layer, so the notary sees
     * the client's details in the editor; FPDI imports only the page beneath,
     * so the sealed copy came out with the details missing. This bakes the
     * layer into the page first, so what was seen is what is sealed.
     */
    public function flatten(string $path): ?string
    {
        return $this->rewrite($path, true);
    }

    /**
     * Does this PDF carry anything drawn on top of its pages that FPDI would drop?
     *
     * Read from the bytes rather than through a parser, because the free parser
     * is exactly what cannot open most of these files. Links and pop-up notes
     * are left out: they add nothing visible to the page, and counting them
     * would send every Word export with a table of contents through a rewrite.
     */
    public function hasOverlay(string $path): bool
    {
        $bytes = @file_get_contents($path);

        if ($bytes === false || $bytes === '') {
            return false;
        }

        if (self::overlayIn($bytes)) {
            return true;
        }

        // Since PDF 1.5 the dictionaries that say so may be packed, compressed,
        // into object streams, where a plain search cannot see them.
        $offset = 0;

        while (($at = strpos($bytes, '/ObjStm', $offset)) !== false) {
            $start = strpos($bytes, 'stream', $at + 7);

            if ($start === false) {
                break;
            }

            $start += 6;
            $start += substr($bytes, $start, 2) === "\r\n" ? 2 : (in_array($bytes[$start] ?? '', ["\n", "\r"], true) ? 1 : 0);
            $end    = strpos($bytes, 'endstream', $start);

            if ($end === false) {
                break;
            }

            $packed = substr($bytes, $start, $end - $start);
            $plain  = @gzuncompress($packed);

            if ($plain === false) {
                $plain = @gzuncompress(rtrim($packed, "\r\n"));
            }

            if ($plain !== false && self::overlayIn($plain)) {
                return true;
            }

            $offset = $end + 9;
        }

        return false;
    }

    private static function overlayIn(string $text): bool
    {
        return (bool) preg_match(
            '#/AcroForm\b|/Subtype\s*/(Widget|FreeText|Stamp|Ink|Square|Circle|Line|Polygon|PolyLine|Highlight|Underline|StrikeOut|Squiggly|Caret)\b#',
            $text,
        );
    }

    private function rewrite(string $path, bool $flatten): ?string
    {
        $tool = $this->tool();

        if ($tool === null || ! is_readable($path)) {
            return null;
        }

        $target = tempnam(sys_get_temp_dir(), 'nvn_pdf14_') . '.pdf';

        $command = $tool === 'qpdf'
            // Unpack the object streams and declare the older version, so the
            // xref is written the classic way rather than as a stream.
            ? array_merge(
                [config('nvn.pdf.qpdf')],
                // Draw every filled field the way a viewer would, then fold
                // each annotation's drawing into the page's own content.
                $flatten ? ['--generate-appearances', '--flatten-annotations=all'] : [],
                ['--object-streams=disable', '--force-version=1.4', $path, $target],
            )
            // pdfwrite re-emits the page content at the requested level. It
            // rewrites rather than rasterises, so the text stays text.
            : array_merge(
                [config('nvn.pdf.ghostscript'), '-q', '-dNOPAUSE', '-dBATCH', '-dSAFER',
                 '-sDEVICE=pdfwrite', '-dCompatibilityLevel=1.4'],
                // Draw the annotations and form fields into the page instead
                // of carrying them across as annotations, and draw what is
                // shown on screen — the editor's view — not only what is
                // flagged for printing.
                $flatten ? ['-dPreserveAnnots=false', '-dShowAcroForm=true', '-dPrinted=false'] : [],
                ['-sOutputFile=' . $target, $path],
            );

        $result = Process::timeout(120)->run($command);

        // qpdf exits 3 on warnings — a file it grumbled about is still a file,
        // and refusing it here would reject documents that seal perfectly well.
        $usable = ($result->successful() || $result->exitCode() === 3)
            && is_file($target)
            && filesize($target) > 0;

        if (! $usable) {
            Log::warning('PDF normalisation failed', [
                'tool'      => $tool,
                'flatten'   => $flatten,
                'exit_code' => $result->exitCode(),
                'error'     => mb_substr($result->errorOutput(), 0, 500),
            ]);

            @unlink($target);

            return null;
        }

        return $target;
    }

    /** 'qpdf', 'gs', or null. */
    public function tool(): ?string
    {
        if (self::$probed) {
            return self::$tool;
        }

        self::$probed = true;

        // Shared hosting sometimes disables the function Symfony's Process
        // needs. Asking first turns a fatal error into a null.
        if (! function_exists('proc_open')) {
            return self::$tool = null;
        }

        // qpdf first: it rewrites the container and leaves the page content
        // byte-for-byte, where Ghostscript regenerates it. On a document
        // somebody may later have to stand behind, the smaller change wins.
        foreach (['qpdf' => 'nvn.pdf.qpdf', 'gs' => 'nvn.pdf.ghostscript'] as $name => $key) {
            $binary = (string) config($key);

            if ($binary === '') {
                continue;
            }

            try {
                if (Process::timeout(10)->run([$binary, '--version'])->successful()) {
                    return self::$tool = $name;
                }
            } catch (\Throwable) {
                // Not installed, not executable, blocked by the host — all the
                // same answer here: try the next one.
            }
        }

        return self::$tool = null;
    }

    /** Testing seam — forget what was probed. */
    public static function flush(): void
    {
        self::$probed = false;
        self::$tool   = null;
    }
}
