<?php

namespace App\Services\Warehouse;

use App\Models\ChinaWarehouse;
use App\Models\CustomerOrder;
use App\Models\Warehouse;

class CargoRouteWaypoints
{
    public const BORDER_LAT = 38.1510;

    public const BORDER_LNG = 74.8010;

    public const BORDER_CROSSED_LAT = 38.1700;

    public const BORDER_CROSSED_LNG = 73.9660;

    public const SORTING_LAT = 38.5450;

    public const SORTING_LNG = 68.8350;

    public const DUSHANBE_LAT = 38.5598;

    public const DUSHANBE_LNG = 68.7870;

    /**
     * Intermediate highway corridor points across China heading toward Kashgar / Kulma Pass.
     *
     * @var list<array{lat: float, lng: float}>
     */
    private const CHINA_CORRIDOR = [
        ['lat' => 30.5928, 'lng' => 114.3055], // Wuhan corridor
        ['lat' => 34.3416, 'lng' => 108.9398], // Xi'an
        ['lat' => 36.0611, 'lng' => 103.8343], // Lanzhou
        ['lat' => 39.7720, 'lng' => 98.2892],  // Jiayuguan
        ['lat' => 42.8256, 'lng' => 93.5150],  // Hami
        ['lat' => 43.8256, 'lng' => 87.6168],  // Urumqi
        ['lat' => 41.7641, 'lng' => 86.1453],  // Korla
        ['lat' => 39.4704, 'lng' => 75.9898],  // Kashgar
    ];

    /**
     * Intermediate corridor points across Tajikistan from Murghab border exit into Dushanbe.
     *
     * @var list<array{lat: float, lng: float}>
     */
    private const TAJIKISTAN_CORRIDOR = [
        ['lat' => 37.4897, 'lng' => 71.5530], // Khorog
        ['lat' => 37.9146, 'lng' => 69.7845], // Kulob
        ['lat' => 38.5563, 'lng' => 69.0135], // Vahdat approach
    ];

    /**
     * Build normalized route geometry, checkpoint pins, and interpolated truck coordinate.
     *
     * @return array<string, mixed>
     */
    public function buildForProgress(
        float $progress,
        ?ChinaWarehouse $chinaWarehouse = null,
        ?Warehouse $destinationWarehouse = null,
        ?string $locale = null,
    ): array {
        $chinaWarehouse ??= ChinaWarehouse::defaultActive();
        $originCoords = $chinaWarehouse?->coordinates() ?? [
            'lat' => ChinaWarehouse::DEFAULT_LATITUDE,
            'lng' => ChinaWarehouse::DEFAULT_LONGITUDE,
        ];

        $destLat = $destinationWarehouse?->latitude !== null
            ? (float) $destinationWarehouse->latitude
            : self::DUSHANBE_LAT;
        $destLng = $destinationWarehouse?->longitude !== null
            ? (float) $destinationWarehouse->longitude
            : self::DUSHANBE_LNG;

        // Build Leg 1: China Warehouse (t = 0.00) -> Tajikistan Border (t = 0.50)
        $leg1Raw = [$originCoords];
        foreach (self::CHINA_CORRIDOR as $wp) {
            if ($wp['lng'] < ($originCoords['lng'] - 1.5) && $wp['lng'] > self::BORDER_LNG + 0.5) {
                $leg1Raw[] = $wp;
            }
        }
        $leg1Raw[] = ['lat' => self::BORDER_LAT, 'lng' => self::BORDER_LNG];

        $leg1Points = $this->assignNormalizedRange($leg1Raw, 0.0, 0.50);

        // Border crossed exit inside Tajikistan (t = 0.55)
        $borderCrossedPoint = [
            'lat' => self::BORDER_CROSSED_LAT,
            'lng' => self::BORDER_CROSSED_LNG,
            't' => 0.55,
        ];

        // Leg 2: Crossed border (t = 0.55) -> Sorting Hub (t = 0.95)
        $leg2Raw = [
            ['lat' => self::BORDER_CROSSED_LAT, 'lng' => self::BORDER_CROSSED_LNG],
            ...self::TAJIKISTAN_CORRIDOR,
            ['lat' => self::SORTING_LAT, 'lng' => self::SORTING_LNG],
        ];
        $leg2Points = $this->assignNormalizedRange($leg2Raw, 0.55, 0.95);

        // Final pin: Arrived at destination warehouse (t = 1.00)
        $destinationPoint = [
            'lat' => round($destLat, 6),
            'lng' => round($destLng, 6),
            't' => 1.0,
        ];

        // Combine vertices ensuring monotonic `t` without duplicating junction points
        $polyline = array_merge(
            $leg1Points,
            [$borderCrossedPoint],
            array_slice($leg2Points, 1),
            [$destinationPoint]
        );

        $clampedProgress = max(0.0, min(1.0, $progress));
        $truck = $this->interpolate($polyline, $clampedProgress);

        $pins = [
            [
                'key' => 'china_warehouse',
                'label' => __('admin.cargo_checkpoint_china_warehouse', [], $locale),
                'lat' => $leg1Points[0]['lat'],
                'lng' => $leg1Points[0]['lng'],
                't' => 0.0,
            ],
            [
                'key' => 'tajikistan_border',
                'label' => __('admin.cargo_checkpoint_tajikistan_border', [], $locale),
                'lat' => self::BORDER_LAT,
                'lng' => self::BORDER_LNG,
                't' => 0.5,
            ],
            [
                'key' => 'sorting',
                'label' => __('admin.cargo_stage_sorting', [], $locale),
                'lat' => self::SORTING_LAT,
                'lng' => self::SORTING_LNG,
                't' => 0.95,
            ],
            [
                'key' => 'tajikistan_warehouse',
                'label' => $destinationWarehouse?->warehouse_name ?: __('admin.cargo_checkpoint_tajikistan_warehouse', [], $locale),
                'lat' => $destinationPoint['lat'],
                'lng' => $destinationPoint['lng'],
                't' => 1.0,
            ],
        ];

        return [
            'polyline' => $polyline,
            'pins' => $pins,
            'truck' => $truck,
        ];
    }

    /**
     * Resolve coordinates along the normalized polyline for a specific step position `t`.
     *
     * @param  list<array{lat: float, lng: float, t: float}>  $polyline
     * @return array{lat: float, lng: float, bearing: float}
     */
    public function interpolate(array $polyline, float $progress): array
    {
        if ($polyline === []) {
            return [
                'lat' => self::DUSHANBE_LAT,
                'lng' => self::DUSHANBE_LNG,
                'bearing' => 270.0,
            ];
        }

        $t = max(0.0, min(1.0, $progress));
        $count = count($polyline);

        if ($count === 1 || $t <= $polyline[0]['t']) {
            $next = $polyline[min(1, $count - 1)];

            return [
                'lat' => $polyline[0]['lat'],
                'lng' => $polyline[0]['lng'],
                'bearing' => $this->bearing($polyline[0], $next),
            ];
        }

        if ($t >= $polyline[$count - 1]['t']) {
            $prev = $polyline[$count - 2];
            $last = $polyline[$count - 1];

            return [
                'lat' => $last['lat'],
                'lng' => $last['lng'],
                'bearing' => $this->bearing($prev, $last),
            ];
        }

        for ($i = 0; $i < $count - 1; $i++) {
            $a = $polyline[$i];
            $b = $polyline[$i + 1];

            if ($t >= $a['t'] && $t <= $b['t']) {
                $span = $b['t'] - $a['t'];
                $factor = $span > 0.000001 ? ($t - $a['t']) / $span : 0.0;

                return [
                    'lat' => round($a['lat'] + (($b['lat'] - $a['lat']) * $factor), 6),
                    'lng' => round($a['lng'] + (($b['lng'] - $a['lng']) * $factor), 6),
                    'bearing' => $this->bearing($a, $b),
                ];
            }
        }

        $last = $polyline[$count - 1];

        return [
            'lat' => $last['lat'],
            'lng' => $last['lng'],
            'bearing' => 270.0,
        ];
    }

    public function resolveDestinationWarehouseForOrder(CustomerOrder $order): ?Warehouse
    {
        return $order->relationLoaded('warehouse')
            ? $order->warehouse
            : $order->warehouse()->first();
    }

    /**
     * @param  list<array{lat: float, lng: float}>  $points
     * @return list<array{lat: float, lng: float, t: float}>
     */
    private function assignNormalizedRange(array $points, float $startT, float $endT): array
    {
        $count = count($points);
        if ($count <= 1) {
            return $count === 1
                ? [['lat' => round($points[0]['lat'], 6), 'lng' => round($points[0]['lng'], 6), 't' => round($startT, 5)]]
                : [];
        }

        $cumulative = [0.0];
        $totalDist = 0.0;

        for ($i = 1; $i < $count; $i++) {
            $dLat = $points[$i]['lat'] - $points[$i - 1]['lat'];
            $dLng = $points[$i]['lng'] - $points[$i - 1]['lng'];
            $seg = hypot($dLat, $dLng);
            $totalDist += $seg;
            $cumulative[] = $totalDist;
        }

        $result = [];
        for ($i = 0; $i < $count; $i++) {
            $ratio = $totalDist > 0 ? ($cumulative[$i] / $totalDist) : ($i / ($count - 1));
            $result[] = [
                'lat' => round((float) $points[$i]['lat'], 6),
                'lng' => round((float) $points[$i]['lng'], 6),
                't' => round($startT + (($endT - $startT) * $ratio), 5),
            ];
        }

        return $result;
    }

    /**
     * Geographic bearing in degrees clockwise from North (0-360).
     *
     * @param  array{lat: float, lng: float}  $from
     * @param  array{lat: float, lng: float}  $to
     */
    private function bearing(array $from, array $to): float
    {
        $lat1 = deg2rad($from['lat']);
        $lat2 = deg2rad($to['lat']);
        $dLon = deg2rad($to['lng'] - $from['lng']);

        if (abs($from['lat'] - $to['lat']) < 0.00001 && abs($from['lng'] - $to['lng']) < 0.00001) {
            return 270.0;
        }

        $y = sin($dLon) * cos($lat2);
        $x = (cos($lat1) * sin($lat2)) - (sin($lat1) * cos($lat2) * cos($dLon));
        $deg = fmod(rad2deg(atan2($y, $x)) + 360.0, 360.0);

        return round($deg, 2);
    }

    /**
     * Build a canonical OpenStreetMap external map link for the given coordinate pair.
     */
    public static function openStreetMapUrl(float|int|string $latitude, float|int|string $longitude, int $zoom = 15): string
    {
        $lat = number_format((float) $latitude, 7, '.', '');
        $lng = number_format((float) $longitude, 7, '.', '');

        return sprintf('https://www.openstreetmap.org/?mlat=%s&mlon=%s#map=%d/%s/%s', $lat, $lng, $zoom, $lat, $lng);
    }
}
