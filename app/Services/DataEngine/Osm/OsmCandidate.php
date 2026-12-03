<?php

namespace App\Services\DataEngine\Osm;

use App\Services\DataEngine\OpeningHoursParser;
use App\Support\PhoneNumber;
use Illuminate\Support\Str;

/**
 * Turns one OpenStreetMap element (from the extract or Overpass) into a
 * discovery candidate: normalised listing fields plus the raw tags as
 * evidence. Shared by the monthly import and the nightly run.
 */
class OsmCandidate
{
    public function __construct(private readonly OpeningHoursParser $hours) {}

    /**
     * @param  array{type: string, id: int, lat: ?float, lon: ?float, tags: array<string, string>}  $e
     * @return array<string, mixed>|null null for unnamed or closed places
     */
    public function fromElement(array $e): ?array
    {
        $t = $e['tags'];
        $name = $this->clean($t['name:en'] ?? $t['name'] ?? null, 120);
        if ($name === null || mb_strlen($name) < 2 || ($t['disused'] ?? null) === 'yes' || isset($t['disused:shop']) || isset($t['was:name'])) {
            return null;
        }

        $street = trim(implode(' ', array_filter([$t['addr:housenumber'] ?? null, $t['addr:street'] ?? null])));
        $pincode = preg_match('/^[1-9]\d{5}$/', $t['addr:postcode'] ?? '') ? $t['addr:postcode'] : null;
        $hoursRaw = $t['opening_hours'] ?? null;

        $amenities = collect([
            'Wheelchair accessible' => ($t['wheelchair'] ?? null) === 'yes',
            'Wi-Fi' => in_array($t['internet_access'] ?? null, ['wlan', 'yes'], true),
            'Outdoor seating' => ($t['outdoor_seating'] ?? null) === 'yes',
            'Home delivery' => ($t['delivery'] ?? null) === 'yes',
            'Takeaway' => ($t['takeaway'] ?? null) === 'yes',
            'Air conditioned' => ($t['air_conditioning'] ?? null) === 'yes',
            'Pure vegetarian' => ($t['diet:vegetarian'] ?? null) === 'only',
        ])->filter()->keys()->values()->all();

        $payments = collect([
            'UPI' => ($t['payment:upi'] ?? null) === 'yes',
            'Cash' => ($t['payment:cash'] ?? null) === 'yes',
            'Cards' => ($t['payment:cards'] ?? $t['payment:credit_cards'] ?? $t['payment:debit_cards'] ?? null) === 'yes',
        ])->filter()->keys()->values()->all();

        return [
            'source' => 'osm',
            'external_id' => "{$e['type']}/{$e['id']}",
            'name' => $name,
            'data' => [
                'description' => null,
                'address_line' => $this->clean($street, 255),
                'locality' => $this->clean($t['addr:suburb'] ?? $t['addr:neighbourhood'] ?? $t['addr:place'] ?? null, 255),
                'pincode' => $pincode,
                'latitude' => $e['lat'],
                'longitude' => $e['lon'],
                'phone' => $this->phone($t['contact:phone'] ?? $t['phone'] ?? null),
                'whatsapp' => $this->phone($t['contact:whatsapp'] ?? null),
                'email' => filter_var($t['contact:email'] ?? $t['email'] ?? null, FILTER_VALIDATE_EMAIL) ?: null,
                'website' => $this->url($t['contact:website'] ?? $t['website'] ?? null),
                'amenities' => $amenities,
                'payment_methods' => $payments,
                'opening_hours' => $hoursRaw,
                'hours' => $this->hours->parse($hoursRaw),
                'cuisine' => isset($t['cuisine']) ? Str::of($t['cuisine'])->replace(['_', ';'], [' ', ', '])->title()->limit(120)->value() : null,
            ],
            'evidence' => [
                'url' => "https://www.openstreetmap.org/{$e['type']}/{$e['id']}",
                'tags' => $t,
            ],
        ];
    }

    public function clean(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim(preg_replace('/\s+/u', ' ', strip_tags($value)));

        return $value === '' ? null : Str::limit($value, $max, '');
    }

    public function phone(?string $raw): ?string
    {
        $first = trim(explode(';', (string) $raw)[0]);
        if ($first === '') {
            return null;
        }
        if ($e164 = PhoneNumber::toE164($first, 'IN')) {
            return $e164;
        }
        $cleaned = preg_replace('/[^\d+ \-]/', '', $first);

        // Landlines and other formats the listing form accepts.
        return preg_match('/^\+?[0-9][0-9 \-]{6,18}$/', (string) $cleaned) ? trim($cleaned) : null;
    }

    public function url(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }
        if (! preg_match('#^https?://#i', $raw)) {
            $raw = 'https://'.$raw;
        }

        return filter_var($raw, FILTER_VALIDATE_URL) && mb_strlen($raw) <= 2048 ? $raw : null;
    }
}
