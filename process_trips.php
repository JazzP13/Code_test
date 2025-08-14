<?php

$inputFile   = __DIR__ . '/points.csv';
$outputFile  = __DIR__ . '/output.geojson';
$rejectsFile = __DIR__ . '/rejects.log';


$timeGapMin  = 25;
$distGapKm   = 2.0; 

function haversine(float $lat1, float $lon1, float $lat2, float $lon2): float {
    $R = 6371;
    $lat1 = deg2rad($lat1);
    $lon1 = deg2rad($lon1);
    $lat2 = deg2rad($lat2);
    $lon2 = deg2rad($lon2);
    $dlat = $lat2 - $lat1;
    $dlon = $lon2 - $lon1;
    $a = sin($dlat / 2) ** 2 + cos($lat1) * cos($lat2) * sin($dlon / 2) ** 2;
    $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
    return $R * $c;
}

$handle = fopen($inputFile, 'r');
if (!$handle) {
    die("Cannot open input file.\n");
}

$header = fgetcsv($handle);
$data = [];
$rejects = [];
while (($row = fgetcsv($handle)) !== false) {
    [$device_id, $lat, $lon, $timestamp] = $row;

    if (!is_numeric($lat) || !is_numeric($lon) || $lat < -90 || $lat > 90 || $lon < -180 || $lon > 180) {
        $rejects[] = implode(',', $row) . " -- Invalid coordinates";
        continue;
    }

    
    $time = strtotime($timestamp);
    if ($time === false) {
        $rejects[] = implode(',', $row) . " -- Invalid timestamp";
        continue;
    }

    $data[] = [
        'device_id' => $device_id,
        'lat' => (float)$lat,
        'lon' => (float)$lon,
        'timestamp' => $timestamp,
        'time' => $time
    ];
}
fclose($handle);

file_put_contents($rejectsFile, implode(PHP_EOL, $rejects));

usort($data, fn($a, $b) => $a['time'] <=> $b['time']);

$trips = [];
$currentTrip = [];
$lastPoint = null;
$tripIndex = 1;

foreach ($data as $point) {
    if ($lastPoint) {
        $timeGap = ($point['time'] - $lastPoint['time']) / 60; // minutes
        $distGap = haversine($lastPoint['lat'], $lastPoint['lon'], $point['lat'], $point['lon']);
        if ($timeGap > $timeGapMin || $distGap > $distGapKm) {
            if ($currentTrip) {
                $trips[] = ['trip_id' => "trip_{$tripIndex}", 'points' => $currentTrip];
                $tripIndex++;
            }
            $currentTrip = [];
        }
    }
    $currentTrip[] = $point;
    $lastPoint = $point;
}
if ($currentTrip) {
    $trips[] = ['trip_id' => "trip_{$tripIndex}", 'points' => $currentTrip];
}


foreach ($trips as &$trip) {
    $points = $trip['points'];
    $totalDist = 0;
    $maxSpeed = 0;
    for ($i = 1; $i < count($points); $i++) {
        $dist = haversine($points[$i-1]['lat'], $points[$i-1]['lon'], $points[$i]['lat'], $points[$i]['lon']);
        $timeHrs = ($points[$i]['time'] - $points[$i-1]['time']) / 3600;
        $speed = $timeHrs > 0 ? $dist / $timeHrs : 0;
        $totalDist += $dist;
        $maxSpeed = max($maxSpeed, $speed);
    }
    $durationMin = (end($points)['time'] - $points[0]['time']) / 60;
    $avgSpeed = $durationMin > 0 ? $totalDist / ($durationMin / 60) : 0;

    $trip['stats'] = [
        'total_distance_km' => round($totalDist, 3),
        'duration_min' => round($durationMin, 1),
        'avg_speed_kmh' => round($avgSpeed, 2),
        'max_speed_kmh' => round($maxSpeed, 2)
    ];
}
unset($trip);

$colors = ['#FF0000','#00FF00','#0000FF','#FFA500','#800080','#00FFFF','#FFC0CB','#808000','#008080','#A52A2A'];
$features = [];
foreach ($trips as $i => $trip) {
    $coords = array_map(fn($p) => [$p['lon'], $p['lat']], $trip['points']);
    $features[] = [
        'type' => 'Feature',
        'properties' => array_merge($trip['stats'], [
            'trip_id' => $trip['trip_id'],
            'color' => $colors[$i % count($colors)]
        ]),
        'geometry' => [
            'type' => 'LineString',
            'coordinates' => $coords
        ]
    ];
}
$geojson = [
    'type' => 'FeatureCollection',
    'features' => $features
];
file_put_contents($outputFile, json_encode($geojson, JSON_PRETTY_PRINT));

echo "Processing complete.\nTrips: " . count($trips) . "\nOutput: $outputFile\nRejects: $rejectsFile\n";
