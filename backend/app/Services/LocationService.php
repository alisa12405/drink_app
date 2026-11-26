<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class LocationService
{
    /**
     * Resolve coordinates to Vietnamese "Phường/Xã - Thành phố/Tỉnh" label with caching and safe fallback.
     *
     * @return array{ward: ?string, city: ?string, label: string}|null
     */
    public function resolve(float $lat, float $lon): ?array
    {
        if (! (bool) config('services.geocoding.enabled', true)) {
            return null;
        }

        $url = trim((string) config('services.geocoding.url', ''));
        if ($url === '') {
            return null;
        }

        $cacheKey = sprintf('geocoding:v2:%.3f:%.3f', $lat, $lon);
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            if (($cached['unavailable'] ?? false) === true) {
                return null;
            }

            return $cached;
        }

        try {
            $response = Http::withHeaders([
                'User-Agent' => (string) config('services.geocoding.user_agent', 'SmartDrinkApp/1.0'),
                'Accept-Language' => 'vi',
            ])
                ->acceptJson()
                ->timeout((int) config('services.geocoding.timeout', 3))
                ->connectTimeout(2)
                ->get($url, [
                    'format' => 'jsonv2',
                    'lat' => $lat,
                    'lon' => $lon,
                    'zoom' => 16,
                    'addressdetails' => 1,
                ])
                ->throw();

            $address = $response->json('address');
            $resolved = is_array($address) ? $this->extractWardAndCity($address) : null;

            if ($resolved !== null) {
                Cache::put($cacheKey, $resolved, (int) config('services.geocoding.cache_ttl', 86400));
            } else {
                Cache::put($cacheKey, ['unavailable' => true], 300);
            }

            return $resolved;
        } catch (Throwable $exception) {
            Cache::put($cacheKey, ['unavailable' => true], 300);
            Log::warning('Reverse geocoding request failed.', [
                'coordinate_bucket' => sprintf('%.2f,%.2f', $lat, $lon),
                'exception' => $exception::class,
            ]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $address
     * @return array{ward: ?string, city: ?string, label: string}|null
     */
    private function extractWardAndCity(array $address): ?array
    {
        $city = $this->firstNonEmpty($address, ['city', 'state', 'province', 'county', 'region']);

        $wardCandidates = ['suburb', 'quarter', 'village', 'town', 'hamlet', 'city_district', 'neighbourhood'];
        $ward = null;

        // First pass: prefer explicit Vietnamese ward/commune prefixes (Phường / Xã / Thị trấn).
        foreach ($wardCandidates as $key) {
            $value = $this->cleanString($address[$key] ?? null);
            if ($value === null || $this->isSamePlace($value, $city)) {
                continue;
            }
            if (preg_match('/^(?:phường|xã|thị trấn)\b/iu', $value) === 1) {
                $ward = $value;
                break;
            }
        }

        // Second pass: fallback to the most specific administrative locality available.
        if ($ward === null) {
            foreach ($wardCandidates as $key) {
                $value = $this->cleanString($address[$key] ?? null);
                if ($value !== null && ! $this->isSamePlace($value, $city)) {
                    $ward = $value;
                    break;
                }
            }
        }

        if ($ward !== null) {
            $ward = $this->stripWardPrefix($ward);
        }

        if ($ward === null && $city === null) {
            return null;
        }

        $label = $ward !== null && $city !== null
            ? "{$ward} - {$city}"
            : ($ward ?? $city);

        return [
            'ward' => $ward,
            'city' => $city,
            'label' => (string) $label,
        ];
    }

    private function stripWardPrefix(string $ward): string
    {
        $stripped = trim((string) preg_replace('/^(?:phường|xã|thị trấn)\s+/iu', '', $ward));
        if ($stripped === '' || ctype_digit($stripped)) {
            return $ward;
        }

        return $stripped;
    }

    /**
     * @param  array<string, mixed>  $address
     * @param  list<string>  $keys
     */
    private function firstNonEmpty(array $address, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $this->cleanString($address[$key] ?? null);
            if ($value !== null) {
                return $value;
            }
        }

        return null;
    }

    private function cleanString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function isSamePlace(string $first, ?string $second): bool
    {
        if ($second === null) {
            return false;
        }

        return mb_strtolower($first, 'UTF-8') === mb_strtolower($second, 'UTF-8');
    }
}
