<?php

namespace STS\Services;

class RouteViaMerger
{
    public const MAX_VIAS = 8;

    /**
     * @param  array<int, array<string, mixed>>  $points
     * @param  array<int, array<string, mixed>>  $vias
     * @return array<int, array<string, mixed>>
     */
    public static function merge(array $points, array $vias): array
    {
        $normalized = self::normalize($vias, count($points));
        if ($normalized === []) {
            return $points;
        }

        $grouped = [];
        foreach ($normalized as $via) {
            $grouped[$via['after_point_index']][] = $via;
        }

        $merged = [];
        $lastIndex = count($points) - 1;
        foreach ($points as $index => $point) {
            $merged[] = $point;
            if ($index >= $lastIndex) {
                continue;
            }
            foreach ($grouped[$index] ?? [] as $via) {
                $merged[] = [
                    'lat' => $via['lat'],
                    'lng' => $via['lng'],
                ];
            }
        }

        return $merged;
    }

    /**
     * @param  array<int, array<string, mixed>>  $vias
     * @return list<array{after_point_index: int, lat: float, lng: float}>
     */
    public static function normalize(array $vias, int $pointCount): array
    {
        $normalized = [];
        $lastInsertableIndex = $pointCount - 2;
        if ($lastInsertableIndex < 0) {
            return [];
        }

        foreach ($vias as $via) {
            if (count($normalized) >= self::MAX_VIAS) {
                break;
            }
            if (! is_array($via) || ! array_key_exists('after_point_index', $via)) {
                continue;
            }
            if (! is_numeric($via['after_point_index']) || ! is_numeric($via['lat'] ?? null) || ! is_numeric($via['lng'] ?? null)) {
                continue;
            }
            $afterPointIndex = (int) $via['after_point_index'];
            if ($afterPointIndex < 0 || $afterPointIndex > $lastInsertableIndex) {
                continue;
            }
            $normalized[] = [
                'after_point_index' => $afterPointIndex,
                'lat' => (float) $via['lat'],
                'lng' => (float) $via['lng'],
            ];
        }

        return $normalized;
    }
}
