<?php
/**
 * Minimal PDF helper for scanned PDFs: counts pages and extracts the embedded
 * raster images (one or more per page) as PNG/JPEG files, in file order.
 * Not a general PDF parser: it handles image XObjects stored as their own
 * stream objects with FlateDecode (raw 8-bit pixels) or DCTDecode (JPEG).
 */
final class PdfImages
{
    public static function pageCount(string $data): int
    {
        return preg_match_all('#/Type\s*/Page(?![a-zA-Z])#', $data);
    }

    /** @return array{pages:int, images:array<int,array>, notes:string[]} */
    public static function extract(string $path, ?string $outDir): array
    {
        $data = file_get_contents($path);
        $notes = [];
        $images = [];
        $pages = self::pageCount($data);
        if ($outDir !== null && !is_dir($outDir)) mkdir($outDir, 0777, true);

        $off = 0;
        $n = 0;
        while (preg_match('#(\d+)\s+(\d+)\s+obj\s*<<#', $data, $m, PREG_OFFSET_CAPTURE, $off)) {
            $objNo = (int)$m[1][0];
            $dictStart = $m[0][1] + strlen($m[0][0]) - 2;
            $sp = strpos($data, 'stream', $dictStart);
            $eo = strpos($data, 'endobj', $dictStart);
            if ($sp === false || ($eo !== false && $eo < $sp)) { $off = $dictStart + 2; continue; }
            $dict = substr($data, $dictStart, $sp - $dictStart);
            $bodyStart = $sp + 6;
            if (substr($data, $bodyStart, 2) === "\r\n") $bodyStart += 2;
            elseif ($data[$bodyStart] === "\n" || $data[$bodyStart] === "\r") $bodyStart += 1;
            $len = null;
            if (preg_match('#/Length\s+(\d+)(?!\s+\d+\s+R)#', $dict, $lm)) $len = (int)$lm[1];
            if ($len === null || substr(ltrim(substr($data, $bodyStart + $len, 12)), 0, 9) !== 'endstream') {
                $es = strpos($data, 'endstream', $bodyStart);
                if ($es === false) break;
                $len = $es - $bodyStart;
            }
            $off = $bodyStart + $len;
            if (!preg_match('#/Subtype\s*/Image#', $dict)) continue;
            $w = preg_match('#/Width\s+(\d+)#', $dict, $x) ? (int)$x[1] : 0;
            $h = preg_match('#/Height\s+(\d+)#', $dict, $x) ? (int)$x[1] : 0;
            $bpc = preg_match('#/BitsPerComponent\s+(\d+)#', $dict, $x) ? (int)$x[1] : 8;
            $isMask = (bool)preg_match('#/ImageMask\s+true#', $dict);
            $raw = substr($data, $bodyStart, $len);
            $n++;
            $rec = ['index' => $n, 'object' => $objNo, 'width' => $w, 'height' => $h, 'file' => null];
            if (preg_match('#/Filter\s*\[?\s*/DCTDecode#', $dict)) {
                $rec['file'] = sprintf('img-%03d.jpg', $n);
                if ($outDir) file_put_contents("$outDir/{$rec['file']}", $raw);
            } elseif (preg_match('#/Filter\s*\[?\s*/FlateDecode#', $dict) && !$isMask && $bpc === 8) {
                $px = @gzuncompress($raw);
                if ($px === false) $px = @gzinflate(substr($raw, 2));
                if ($px === false) { $notes[] = "image $n (obj $objNo): cannot inflate"; $images[] = $rec; continue; }
                $pred = preg_match('#/Predictor\s+(\d+)#', $dict, $x) ? (int)$x[1] : 1;
                $comps = 0;
                foreach ([3, 1, 4] as $c) {
                    $expect = $w * $h * $c + ($pred >= 10 ? $h : 0);
                    if (strlen($px) === $expect) { $comps = $c; break; }
                }
                if ($comps === 0 || $comps === 4) {
                    $notes[] = "image $n (obj $objNo): {$w}x{$h} unexpected pixel layout (" . strlen($px) . " bytes)";
                    $rec['smask_or_unsupported'] = true;
                    $images[] = $rec;
                    continue;
                }
                // Soft masks (alpha channels) are gray images referenced by /SMask; skip pure masks.
                $rec['components'] = $comps;
                $rec['file'] = sprintf('img-%03d.png', $n);
                if ($outDir) file_put_contents("$outDir/{$rec['file']}", self::png($px, $w, $h, $comps, $pred >= 10));
            } else {
                $notes[] = "image $n (obj $objNo): unsupported encoding";
            }
            $images[] = $rec;
        }
        return ['pages' => $pages, 'images' => $images, 'notes' => $notes];
    }

    private static function png(string $px, int $w, int $h, int $comps, bool $hasFilterBytes): string
    {
        if (!$hasFilterBytes) {
            $row = $w * $comps;
            $s = '';
            for ($y = 0; $y < $h; $y++) $s .= "\0" . substr($px, $y * $row, $row);
            $px = $s;
        }
        $chunk = fn(string $t, string $d) => pack('N', strlen($d)) . $t . $d . pack('N', crc32($t . $d));
        $ihdr = pack('NNCCCCC', $w, $h, 8, $comps === 3 ? 2 : 0, 0, 0, 0);
        return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', $ihdr) . $chunk('IDAT', gzcompress($px, 6)) . $chunk('IEND', '');
    }
}
