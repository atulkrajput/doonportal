<?php

namespace App\Services\DataEngine\Osm;

use RuntimeException;

/**
 * Streams an OpenStreetMap .osm.pbf file (the format Geofabrik publishes)
 * without any extension or library: protobuf is decoded by hand and blocks
 * are zlib-inflated one at a time, so memory stays small.
 *
 * Only what the import needs is read: tagged nodes, and tagged ways placed
 * at the average of their nodes (relations are skipped; shops and offices
 * are almost always nodes or simple building outlines). Coordinates of
 * nodes inside the bounding box are kept, packed, so ways can be placed.
 *
 * Format: https://wiki.openstreetmap.org/wiki/PBF_Format
 */
class PbfReader
{
    /** Features this reader understands; anything else in the header is refused. */
    private const SUPPORTED = ['OsmSchema-V0.6', 'DenseNodes'];

    /** @var array<int, int> node id => packed (lat, lon) inside the box, for placing ways */
    private array $coords = [];

    private float $south;

    private float $west;

    private float $north;

    private float $east;

    /** @var array{blocks: int, nodes: int, ways: int, emitted: int} */
    private array $stats = ['blocks' => 0, 'nodes' => 0, 'ways' => 0, 'emitted' => 0];

    /**
     * @param  array{0: float, 1: float, 2: float, 3: float}  $bbox  south, west, north, east
     * @param  callable(array<string, string>): bool  $wanted  should an element with these tags be emitted?
     * @param  callable(array{type: string, id: int, lat: float, lon: float, tags: array<string, string>}): void  $emit
     * @return array{blocks: int, nodes: int, ways: int, emitted: int}
     */
    public function read(string $path, array $bbox, callable $wanted, callable $emit): array
    {
        [$this->south, $this->west, $this->north, $this->east] = array_map('floatval', $bbox);
        if ($this->north - $this->south > 1.6 || $this->east - $this->west > 1.6) {
            throw new RuntimeException('The bounding box is too large for this reader (max 1.6 degrees each way).');
        }
        $this->coords = [];
        $this->stats = ['blocks' => 0, 'nodes' => 0, 'ways' => 0, 'emitted' => 0];

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Cannot open {$path}.");
        }

        try {
            while (! feof($handle)) {
                $lengthBytes = fread($handle, 4);
                if ($lengthBytes === '' || $lengthBytes === false) {
                    break;
                }
                if (strlen($lengthBytes) !== 4) {
                    throw new RuntimeException('Truncated .osm.pbf file (block header length).');
                }
                $headerLength = unpack('N', $lengthBytes)[1];
                if ($headerLength <= 0 || $headerLength > 64 * 1024) {
                    throw new RuntimeException('Not an .osm.pbf file (bad block header).');
                }
                $header = $this->message($this->readExactly($handle, $headerLength));
                $type = $header[1][0] ?? null;
                $size = (int) ($header[3][0] ?? 0);
                if ($size <= 0 || $size > 32 * 1024 * 1024) {
                    throw new RuntimeException('Not an .osm.pbf file (bad block size).');
                }
                $data = $this->blobData($this->readExactly($handle, $size));

                if ($type === 'OSMHeader') {
                    $this->checkHeader($data);
                } elseif ($type === 'OSMData') {
                    $this->stats['blocks']++;
                    $this->primitiveBlock($data, $wanted, $emit);
                }
            }
        } finally {
            fclose($handle);
            $this->coords = [];
        }

        return $this->stats;
    }

    private function readExactly($handle, int $length): string
    {
        $buffer = '';
        while (strlen($buffer) < $length && ! feof($handle)) {
            $chunk = fread($handle, $length - strlen($buffer));
            if ($chunk === false) {
                break;
            }
            $buffer .= $chunk;
        }
        if (strlen($buffer) !== $length) {
            throw new RuntimeException('Truncated .osm.pbf file.');
        }

        return $buffer;
    }

    private function blobData(string $blob): string
    {
        $fields = $this->message($blob);
        if (isset($fields[1][0])) {
            return $fields[1][0]; // raw
        }
        if (isset($fields[3][0])) {
            $inflated = @gzuncompress($fields[3][0]);
            if ($inflated === false) {
                throw new RuntimeException('Corrupt compressed block in the .osm.pbf file.');
            }

            return $inflated;
        }

        throw new RuntimeException('Unsupported block compression in the .osm.pbf file (only zlib is supported).');
    }

    private function checkHeader(string $data): void
    {
        $required = $this->message($data)[4] ?? [];
        $unknown = array_diff($required, self::SUPPORTED);
        if ($unknown !== []) {
            throw new RuntimeException('The .osm.pbf file needs unsupported features: '.implode(', ', $unknown).'.');
        }
    }

    private function primitiveBlock(string $data, callable $wanted, callable $emit): void
    {
        $block = $this->message($data);
        $strings = isset($block[1][0]) ? ($this->message($block[1][0])[1] ?? []) : [];
        $granularity = (int) ($block[17][0] ?? 100);
        $latOffset = (int) ($block[19][0] ?? 0);
        $lonOffset = (int) ($block[20][0] ?? 0);

        foreach ($block[2] ?? [] as $groupBytes) {
            $group = $this->message($groupBytes);
            foreach ($group[2] ?? [] as $dense) {
                $this->denseNodes($dense, $strings, $granularity, $latOffset, $lonOffset, $wanted, $emit);
            }
            foreach ($group[1] ?? [] as $node) {
                $this->node($node, $strings, $granularity, $latOffset, $lonOffset, $wanted, $emit);
            }
            foreach ($group[3] ?? [] as $way) {
                $this->way($way, $strings, $wanted, $emit);
            }
            // Relations (field 4) and changesets are not used.
        }
    }

    /**
     * @param  list<string>  $strings
     */
    private function denseNodes(string $bytes, array $strings, int $granularity, int $latOffset, int $lonOffset, callable $wanted, callable $emit): void
    {
        $f = $this->message($bytes);
        $ids = $this->packedVarints($f[1][0] ?? '');
        $lats = $this->packedVarints($f[8][0] ?? '');
        $lons = $this->packedVarints($f[9][0] ?? '');
        $keysVals = $this->packedVarints($f[10][0] ?? '');

        $id = $lat = $lon = 0;
        $kv = 0;
        $kvCount = count($keysVals);
        $count = count($ids);
        for ($i = 0; $i < $count; $i++) {
            $id += self::zigzag($ids[$i]);
            $lat += self::zigzag($lats[$i]);
            $lon += self::zigzag($lons[$i]);

            $tags = [];
            // keys_vals: key, value, key, value, ..., 0 per node (absent when no node has tags).
            while ($kv < $kvCount) {
                $k = $keysVals[$kv++];
                if ($k === 0) {
                    break;
                }
                $v = $keysVals[$kv++] ?? 0;
                $tags[$strings[$k] ?? ''] = $strings[$v] ?? '';
            }

            $this->stats['nodes']++;
            $this->placeNode($id, 1e-9 * ($latOffset + $granularity * $lat), 1e-9 * ($lonOffset + $granularity * $lon), $tags, $wanted, $emit);
        }
    }

    /**
     * @param  list<string>  $strings
     */
    private function node(string $bytes, array $strings, int $granularity, int $latOffset, int $lonOffset, callable $wanted, callable $emit): void
    {
        $f = $this->message($bytes);
        $keys = $this->packedVarints($f[2][0] ?? '');
        $vals = $this->packedVarints($f[3][0] ?? '');
        $tags = [];
        foreach ($keys as $i => $k) {
            $tags[$strings[$k] ?? ''] = $strings[$vals[$i] ?? 0] ?? '';
        }
        $this->stats['nodes']++;
        $this->placeNode(
            self::zigzag((int) ($f[1][0] ?? 0)),
            1e-9 * ($latOffset + $granularity * self::zigzag((int) ($f[8][0] ?? 0))),
            1e-9 * ($lonOffset + $granularity * self::zigzag((int) ($f[9][0] ?? 0))),
            $tags, $wanted, $emit,
        );
    }

    /**
     * @param  array<string, string>  $tags
     */
    private function placeNode(int $id, float $lat, float $lon, array $tags, callable $wanted, callable $emit): void
    {
        if ($lat < $this->south || $lat > $this->north || $lon < $this->west || $lon > $this->east) {
            return;
        }
        // Packed into one integer (24 bits each, 1e-7 degree steps) to keep memory small.
        $this->coords[$id] = ((int) round(($lat - $this->south) * 1e7) << 24) | (int) round(($lon - $this->west) * 1e7);

        if ($tags !== [] && $wanted($tags)) {
            $this->stats['emitted']++;
            $emit(['type' => 'node', 'id' => $id, 'lat' => round($lat, 7), 'lon' => round($lon, 7), 'tags' => $tags]);
        }
    }

    /**
     * @param  list<string>  $strings
     */
    private function way(string $bytes, array $strings, callable $wanted, callable $emit): void
    {
        $this->stats['ways']++;
        $f = $this->message($bytes);
        $keys = $this->packedVarints($f[2][0] ?? '');
        if ($keys === []) {
            return;
        }
        $vals = $this->packedVarints($f[3][0] ?? '');
        $tags = [];
        foreach ($keys as $i => $k) {
            $tags[$strings[$k] ?? ''] = $strings[$vals[$i] ?? 0] ?? '';
        }
        if (! $wanted($tags)) {
            return;
        }

        // Average of the way's nodes inside the box (a closed outline repeats its first node once).
        $ref = 0;
        $seen = [];
        $sumLat = $sumLon = 0;
        foreach ($this->packedVarints($f[8][0] ?? '') as $delta) {
            $ref += self::zigzag($delta);
            if (isset($seen[$ref]) || ! isset($this->coords[$ref])) {
                continue;
            }
            $seen[$ref] = true;
            $packed = $this->coords[$ref];
            $sumLat += $packed >> 24;
            $sumLon += $packed & 0xFFFFFF;
        }
        $n = count($seen);
        if ($n === 0) {
            return; // entirely outside the box
        }

        $this->stats['emitted']++;
        $emit([
            'type' => 'way',
            'id' => (int) ($f[1][0] ?? 0),
            'lat' => round($this->south + $sumLat / $n / 1e7, 7),
            'lon' => round($this->west + $sumLon / $n / 1e7, 7),
            'tags' => $tags,
        ]);
    }

    /**
     * Decode one protobuf message into field number => list of values
     * (ints for varints, strings for length-delimited fields).
     *
     * @return array<int, list<int|string>>
     */
    private function message(string $bytes): array
    {
        $fields = [];
        $pos = 0;
        $length = strlen($bytes);
        while ($pos < $length) {
            $key = $this->varint($bytes, $pos);
            $field = $key >> 3;
            switch ($key & 7) {
                case 0:
                    $fields[$field][] = $this->varint($bytes, $pos);
                    break;
                case 1:
                    $fields[$field][] = unpack('P', substr($bytes, $pos, 8))[1];
                    $pos += 8;
                    break;
                case 2:
                    $size = $this->varint($bytes, $pos);
                    $fields[$field][] = substr($bytes, $pos, $size);
                    $pos += $size;
                    break;
                case 5:
                    $fields[$field][] = unpack('V', substr($bytes, $pos, 4))[1];
                    $pos += 4;
                    break;
                default:
                    throw new RuntimeException('Corrupt .osm.pbf data (unknown field type).');
            }
        }

        return $fields;
    }

    private function varint(string $bytes, int &$pos): int
    {
        $result = 0;
        $shift = 0;
        do {
            if (! isset($bytes[$pos])) {
                throw new RuntimeException('Corrupt .osm.pbf data (truncated number).');
            }
            $byte = ord($bytes[$pos++]);
            $result |= ($byte & 0x7F) << $shift;
            $shift += 7;
        } while ($byte >= 0x80 && $shift < 64);

        return $result;
    }

    /**
     * @return list<int>
     */
    private function packedVarints(string $bytes): array
    {
        $out = [];
        $pos = 0;
        $length = strlen($bytes);
        while ($pos < $length) {
            $result = 0;
            $shift = 0;
            do {
                $byte = ord($bytes[$pos++]);
                $result |= ($byte & 0x7F) << $shift;
                $shift += 7;
            } while ($byte >= 0x80 && $pos < $length);
            $out[] = $result;
        }

        return $out;
    }

    private static function zigzag(int $n): int
    {
        return ($n >> 1) ^ -($n & 1);
    }
}
