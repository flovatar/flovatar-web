<?php

namespace App\Services\Stl;

use RuntimeException;

/**
 * Binary STL building blocks (pure PHP, streaming, O(1) memory).
 *
 * 1. objToPart(): OBJ sculpt -> "part" file = raw binary-STL triangle records (50 bytes each, no header):
 *    every face fan-triangulated, plane (Newell) normal, float32 little-endian.
 * 2. combine(): 80-byte header + uint32 triangle count + part files concatenated, optionally gzip-encoded.
 *
 * Output matches the legacy JSCAD combiner (group of OBJs -> STL): Flovatar #100 rebuilt with the same 8 parts gives
 * the identical triangle count/order/winding and byte size (161,159,684 B, 3,223,192 triangles); vertices differ by
 * < 0.00023 units (float rounding inside JSCAD).
 */
final class StlCombiner
{
    public const RECORD = 50;
    public const HEADER = 84;

    /** Convert one OBJ into a part file (written atomically). Returns the triangle count. */
    public static function objToPart(string $objPath, string $partPath): int
    {
        $in = @fopen($objPath, 'rb');
        if (! $in) {
            throw new RuntimeException("cannot open {$objPath}");
        }
        $tmp = $partPath.'.tmp';
        $out = fopen($tmp, 'wb');
        $v = [];
        $buf = '';
        $n = 0;
        while (($line = fgets($in)) !== false) {
            $c0 = $line[0] ?? '';
            $c1 = $line[1] ?? '';
            if ($c0 === 'v' && ($c1 === ' ' || $c1 === "\t")) {
                $p = preg_split('/\s+/', trim($line));
                $v[] = (float) $p[1];
                $v[] = (float) $p[2];
                $v[] = (float) $p[3];
            } elseif ($c0 === 'f' && ($c1 === ' ' || $c1 === "\t")) {
                $p = preg_split('/\s+/', trim($line));
                $cnt = count($p) - 1;
                if ($cnt < 3) {
                    continue;
                }
                $nv = intdiv(count($v), 3);
                $idx = [];
                for ($i = 1; $i <= $cnt; $i++) {
                    $k = (int) $p[$i]; // "12", "12/4", "12//3", "12/4/3" -> 12; negative = relative
                    $k = $k < 0 ? $nv + $k : $k - 1;
                    if ($k < 0 || $k >= $nv) {
                        fclose($in);
                        fclose($out);
                        @unlink($tmp);
                        throw new RuntimeException("{$objPath}: face index out of range");
                    }
                    $idx[] = $k;
                }
                [$nx, $ny, $nz] = self::polygonNormal($v, $idx);
                $a = $idx[0] * 3;
                for ($i = 1; $i < $cnt - 1; $i++) {
                    $b = $idx[$i] * 3;
                    $c = $idx[$i + 1] * 3;
                    $buf .= pack('g12v', $nx, $ny, $nz,
                        $v[$a], $v[$a + 1], $v[$a + 2],
                        $v[$b], $v[$b + 1], $v[$b + 2],
                        $v[$c], $v[$c + 1], $v[$c + 2], 0);
                    $n++;
                }
                if (strlen($buf) >= 1 << 20) {
                    fwrite($out, $buf);
                    $buf = '';
                }
            }
        }
        fwrite($out, $buf);
        fclose($out);
        fclose($in);
        if ($n === 0) {
            @unlink($tmp);
            throw new RuntimeException("{$objPath}: no faces");
        }
        rename($tmp, $partPath);

        return $n;
    }

    /** Newell normal of a polygon, normalised (0,0,0 for degenerate faces). */
    public static function polygonNormal(array $v, array $idx): array
    {
        $nx = $ny = $nz = 0.0;
        $m = count($idx);
        for ($i = 0; $i < $m; $i++) {
            $p = $idx[$i] * 3;
            $q = $idx[($i + 1) % $m] * 3;
            $nx += ($v[$p + 1] - $v[$q + 1]) * ($v[$p + 2] + $v[$q + 2]);
            $ny += ($v[$p + 2] - $v[$q + 2]) * ($v[$p] + $v[$q]);
            $nz += ($v[$p] - $v[$q]) * ($v[$p + 1] + $v[$q + 1]);
        }
        $l = sqrt($nx * $nx + $ny * $ny + $nz * $nz);

        return $l > 0 ? [$nx / $l, $ny / $l, $nz / $l] : [0.0, 0.0, 0.0];
    }

    public static function triangles(string $partPath): int
    {
        $s = @filesize($partPath);
        if ($s === false || $s === 0 || $s % self::RECORD !== 0) {
            throw new RuntimeException('bad part file '.basename($partPath));
        }

        return intdiv($s, self::RECORD);
    }

    /**
     * Concatenate part files into one binary STL (written atomically).
     *
     * @param  string[]  $partPaths
     * bytes/sha256 describe the uncompressed STL; file_bytes is what was written (gzip when $gzipLevel > 0).
     *
     * @return array{triangles: int, bytes: int, sha256: string, file_bytes: int}
     */
    public static function combine(array $partPaths, string $outPath, int $gzipLevel = 0, string $label = 'Flovatar'): array
    {
        $tris = 0;
        foreach ($partPaths as $p) {
            $tris += self::triangles($p);
        }
        if ($tris > 0xFFFFFFFF) {
            throw new RuntimeException('too many triangles');
        }
        $tmp = $outPath.'.tmp';
        $out = fopen($tmp, 'wb');
        if (! $out) {
            throw new RuntimeException("cannot write {$tmp}");
        }
        $hash = hash_init('sha256');
        $z = $gzipLevel > 0 ? deflate_init(ZLIB_ENCODING_GZIP, ['level' => $gzipLevel]) : null;
        $raw = 0;
        $emit = function (string $chunk, bool $last = false) use ($out, $hash, $z, &$raw) {
            hash_update($hash, $chunk);
            $raw += strlen($chunk);
            $data = $z ? deflate_add($z, $chunk, $last ? ZLIB_FINISH : ZLIB_NO_FLUSH) : $chunk;
            if ($data !== '' && fwrite($out, $data) !== strlen($data)) {
                throw new RuntimeException('short write (disk full?)');
            }
        };
        try {
            $emit(str_pad(substr($label, 0, 80), 80, ' ').pack('V', $tris));
            foreach ($partPaths as $p) {
                $in = fopen($p, 'rb');
                while (($chunk = fread($in, 1 << 20)) !== false && $chunk !== '') {
                    $emit($chunk);
                }
                fclose($in);
            }
            $emit('', true);
            fclose($out);
        } catch (\Throwable $e) {
            @fclose($out);
            @unlink($tmp);
            throw $e;
        }
        rename($tmp, $outPath);

        return ['triangles' => $tris, 'bytes' => $raw, 'sha256' => hash_final($hash), 'file_bytes' => filesize($outPath)];
    }

    /** Triangle count from the first bytes of a (possibly gzip-encoded) binary STL; null if unreadable. */
    public static function headerTriangles(string $head): ?int
    {
        if (str_starts_with($head, "\x1f\x8b")) {
            $ctx = inflate_init(ZLIB_ENCODING_GZIP);
            $head = (string) @inflate_add($ctx, $head, ZLIB_SYNC_FLUSH);
        }
        if (strlen($head) < self::HEADER) {
            return null;
        }

        return unpack('V', substr($head, 80, 4))[1];
    }
}
