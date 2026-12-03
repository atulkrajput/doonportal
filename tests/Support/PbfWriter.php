<?php

namespace Tests\Support;

/**
 * Writes small but real .osm.pbf files for tests (dense nodes and ways,
 * zlib-compressed blocks), so the reader is tested against the actual format.
 */
class PbfWriter
{
    /**
     * @param  list<array{id: int, lat: float, lon: float, tags?: array<string, string>}>  $nodes
     * @param  list<array{id: int, refs: list<int>, tags?: array<string, string>}>  $ways
     */
    public static function write(string $path, array $nodes, array $ways = []): void
    {
        $header = self::field(4, 'OsmSchema-V0.6').self::field(4, 'DenseNodes');
        $out = self::blob('OSMHeader', $header);

        $strings = [''];
        $index = function (string $s) use (&$strings): int {
            $i = array_search($s, $strings, true);
            if ($i === false) {
                $strings[] = $s;
                $i = count($strings) - 1;
            }

            return $i;
        };

        // Dense nodes: delta-coded ids and coordinates (granularity 100 nanodegrees).
        $ids = $lats = $lons = $kv = '';
        $prevId = $prevLat = $prevLon = 0;
        $anyTags = false;
        foreach ($nodes as $n) {
            $lat = (int) round($n['lat'] * 1e7);
            $lon = (int) round($n['lon'] * 1e7);
            $ids .= self::varint(self::zigzag($n['id'] - $prevId));
            $lats .= self::varint(self::zigzag($lat - $prevLat));
            $lons .= self::varint(self::zigzag($lon - $prevLon));
            [$prevId, $prevLat, $prevLon] = [$n['id'], $lat, $lon];
            foreach ($n['tags'] ?? [] as $k => $v) {
                $kv .= self::varint($index($k)).self::varint($index($v));
                $anyTags = true;
            }
            $kv .= self::varint(0);
        }
        $dense = self::field(1, $ids).self::field(8, $lats).self::field(9, $lons).($anyTags ? self::field(10, $kv) : '');
        $groups = self::field(2, self::field(2, $dense));

        if ($ways !== []) {
            $wayBytes = '';
            foreach ($ways as $w) {
                $keys = $vals = $refs = '';
                foreach ($w['tags'] ?? [] as $k => $v) {
                    $keys .= self::varint($index($k));
                    $vals .= self::varint($index($v));
                }
                $prev = 0;
                foreach ($w['refs'] as $ref) {
                    $refs .= self::varint(self::zigzag($ref - $prev));
                    $prev = $ref;
                }
                $wayBytes .= self::field(3, self::fieldVarint(1, $w['id']).self::field(2, $keys).self::field(3, $vals).self::field(8, $refs));
            }
            $groups .= self::field(2, $wayBytes);
        }

        $table = implode('', array_map(fn ($s) => self::field(1, $s), $strings));
        $out .= self::blob('OSMData', self::field(1, $table).$groups);

        file_put_contents($path, $out);
    }

    private static function blob(string $type, string $data): string
    {
        $blob = self::fieldVarint(2, strlen($data)).self::field(3, gzcompress($data));
        $header = self::field(1, $type).self::fieldVarint(3, strlen($blob));

        return pack('N', strlen($header)).$header.$blob;
    }

    private static function field(int $number, string $bytes): string
    {
        return self::varint(($number << 3) | 2).self::varint(strlen($bytes)).$bytes;
    }

    private static function fieldVarint(int $number, int $value): string
    {
        return self::varint($number << 3).self::varint($value);
    }

    private static function varint(int $value): string
    {
        $out = '';
        do {
            $byte = $value & 0x7F;
            $value >>= 7;
            $out .= chr($value > 0 ? $byte | 0x80 : $byte);
        } while ($value > 0);

        return $out;
    }

    private static function zigzag(int $n): int
    {
        return $n >= 0 ? $n << 1 : (-$n << 1) - 1;
    }
}
