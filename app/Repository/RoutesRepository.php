<?php

namespace STS\Repository;

use STS\Models\NodeGeo;

class RoutesRepository
{
    public function __construct() {}

    // Ecuacion de la circunferencia: (x - cx)^2 + (y - cy)^2 = r^2
    // $expresion = "(POW(lat - $cx, 2) + POW(lng - $cy, 2)) = POW($radius, 2)";
    public function getPotentialsNodes($n1, $n2)
    {
        $maxLat = max((float) $n1->lat, (float) $n2->lat);
        $minLat = min((float) $n1->lat, (float) $n2->lat);
        $maxLng = max((float) $n1->lng, (float) $n2->lng);
        $minLng = min((float) $n1->lng, (float) $n2->lng);
        $latDiff = 0.5;
        $query = NodeGeo::whereBetween('lat', [$minLat - $latDiff, $maxLat + $latDiff]);
        // 1 / (cos(lat) * 110)
        // FIXME
        $lngDiff = 2;
        $query->whereBetween('lng', [$minLng - $lngDiff, $maxLng + $lngDiff]);

        return $query->get();
    }

    public function autocomplete($name, $country, $multicountry)
    {
        // sometime someone will implement full text search
        $query = NodeGeo::query();
        foreach ($this->autocompleteSearchTokens((string) $name) as $token) {
            $query->whereRaw(
                "CONCAT_WS(' ', name, alt_name, state, country) like ?",
                '%'.$token.'%'
            );
        }

        if (! $multicountry) {
            $query->where('country', $country);
        }

        $query->orderBy('importance', 'DESC');
        $query->limit(5);

        return $query->get();
    }

    /**
     * @return list<string>
     */
    private function autocompleteSearchTokens(string $name): array
    {
        $normalized = $this->normalizeCountryNamesInSearch($name);
        $withoutSeparators = preg_replace('/[,;]+/', ' ', $normalized) ?? $normalized;
        $parts = preg_split('/\s+/u', trim($withoutSeparators), -1, PREG_SPLIT_NO_EMPTY);

        return is_array($parts) ? $parts : [];
    }

    private function normalizeCountryNamesInSearch(string $name): string
    {
        $countryNamesToCodes = [
            'chile' => 'CHL',
            'argentina' => 'ARG',
            'brasil' => 'BRA',
            'brazil' => 'BRA',
            'uruguay' => 'URY',
            'paraguay' => 'PAR',
        ];

        foreach ($countryNamesToCodes as $countryName => $code) {
            $name = preg_replace('/\b'.preg_quote($countryName, '/').'\b/iu', $code, $name) ?? $name;
        }

        return $name;
    }

    public function saveRoute($route, $points)
    {
        $nodeIds = [];
        foreach ($points as $node) {
            $nodeIds[] = $node->id;
        }
        // sync remueve los nodos iniciales
        $route->nodes()->sync($nodeIds);
        $route->processed = true;
        $route->save();
    }
}
