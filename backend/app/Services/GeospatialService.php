<?php

namespace App\Services;

use App\Models\GeographicalPlace;
use App\Models\NarratorTrajectory;
use App\Models\Corpus\CorpusNarrator;
use Illuminate\Support\Facades\DB;

class GeospatialService
{
    /**
     * Classical Islamic Hadith centers (Arabic substring -> [name_en, region, lat, lng]).
     */
    private const CLASSICAL_CENTERS = [
        'المدينة'   => ['Madinah', 'Hijaz', 24.4672, 39.6111],
        'مكة'       => ['Makkah', 'Hijaz', 21.4225, 39.8262],
        'الكوفة'    => ['Kufah', 'Iraq', 32.0346, 44.4031],
        'البصرة'    => ['Basrah', 'Iraq', 30.5085, 47.7804],
        'بغداد'     => ['Baghdad', 'Iraq', 33.3152, 44.3661],
        'واسط'      => ['Wasit', 'Iraq', 32.1900, 46.2900],
        'الموصل'    => ['Mosul', 'Iraq', 36.3489, 43.1577],
        'دمشق'      => ['Damascus', 'Sham', 33.5138, 36.2765],
        'حمص'       => ['Homs', 'Sham', 34.7324, 36.7137],
        'حلب'       => ['Aleppo', 'Sham', 36.2021, 37.1343],
        'الشام'     => ['Al-Sham', 'Sham', 33.5138, 36.2765],
        'فلسطين'    => ['Palestine', 'Sham', 31.7683, 35.2137],
        'بيت المقدس'=> ['Jerusalem', 'Sham', 31.7767, 35.2345],
        'مصر'       => ['Egypt (Fustat)', 'Egypt', 30.0061, 31.2333],
        'الفسطاط'   => ['Fustat', 'Egypt', 30.0061, 31.2333],
        'الإسكندرية'=> ['Alexandria', 'Egypt', 31.2001, 29.9187],
        'اليمن'     => ['Yemen', 'Yemen', 15.3694, 44.1910],
        'صنعاء'     => ['Sanaa', 'Yemen', 15.3694, 44.1910],
        'نيسابور'   => ['Nishapur', 'Khurasan', 36.2133, 58.7958],
        'مرو'       => ['Marw', 'Khurasan', 37.6619, 62.1919],
        'بخارى'     => ['Bukhara', 'Transoxiana', 39.7747, 64.4286],
        'سمرقند'    => ['Samarkand', 'Transoxiana', 39.6542, 66.9597],
        'بلخ'       => ['Balkh', 'Khurasan', 36.7563, 66.8972],
        'هراة'      => ['Herat', 'Khurasan', 34.3529, 62.2040],
        'خراسان'    => ['Khurasan', 'Khurasan', 36.2605, 59.6168],
        'الري'      => ['Rayy', 'Jibal', 35.5975, 51.4344],
        'أصبهان'    => ['Isfahan', 'Jibal', 32.6546, 51.6680],
        'همذان'     => ['Hamadhan', 'Jibal', 34.7992, 48.5150],
        'طوس'       => ['Tus', 'Khurasan', 36.4864, 59.5186],
        'جرجان'     => ['Jurjan', 'Tabaristan', 36.8427, 54.4439],
        'حران'      => ['Harran', 'Jazira', 36.8644, 39.0314],
        'الرقة'     => ['Raqqa', 'Jazira', 35.9528, 39.0079],
        'الجزيرة'   => ['Al-Jazira', 'Jazira', 36.8644, 39.0314],
        'الأندلس'   => ['Al-Andalus', 'Maghrib', 37.8882, -4.7794],
        'قرطبة'     => ['Cordoba', 'Maghrib', 37.8882, -4.7794],
        'القيروان'  => ['Kairouan', 'Maghrib', 35.6781, 10.0963],
    ];

    private function geocodeClassicalPlace(?string $raw): ?array
    {
        if (!$raw || trim($raw) === '') {
            return null;
        }
        foreach (self::CLASSICAL_CENTERS as $ar => [$en, $region, $lat, $lng]) {
            if (mb_strpos($raw, $ar) !== false) {
                return [
                    'place_name_ar' => $raw,
                    'place_name_en' => $en,
                    'region' => $region,
                    'lat' => $lat,
                    'lng' => $lng,
                ];
            }
        }
        return null;
    }

    private function getCorpusGeoFallback(int $narratorId): array
    {
        try {
            $geo = DB::connection('pgsql_corpus')
                ->table('narrator_geo_ext')
                ->where('narrator_id', $narratorId)
                ->first();
        } catch (\Throwable $e) {
            return [];
        }
        if (!$geo) {
            return [];
        }
        $stops = [];
        if (!empty($geo->iqama)) {
            $loc = $this->geocodeClassicalPlace($geo->iqama);
            if ($loc) {
                $stops[] = array_merge($loc, [
                    'type' => 'residence',
                    'year_start' => $geo->birth_year,
                    'year_end' => $geo->death_year,
                    'is_inferred' => false,
                    'evidence' => 'corpus.narrator_geo_ext (iqama)',
                ]);
            }
        }
        if (!empty($geo->death_place) && $geo->death_place !== $geo->iqama) {
            $loc = $this->geocodeClassicalPlace($geo->death_place);
            if ($loc) {
                $stops[] = array_merge($loc, [
                    'type' => 'death',
                    'year_start' => $geo->death_year,
                    'year_end' => $geo->death_year,
                    'is_inferred' => false,
                    'evidence' => 'corpus.narrator_geo_ext (death_place)',
                ]);
            }
        }
        return $stops;
    }
    /**
     * Retrieve all historical places with GeoJSON feature collection.
     */
    public function getPlacesFeatureCollection(): array
    {
        $places = GeographicalPlace::all();

        $features = [];
        foreach ($places as $place) {
            $features[] = [
                'type' => 'Feature',
                'geometry' => [
                    'type' => 'Point',
                    'coordinates' => [$place->longitude, $place->latitude],
                ],
                'properties' => [
                    'id' => $place->id,
                    'name_ar' => $place->canonical_name_ar,
                    'name_en' => $place->canonical_name_en,
                    'region' => $place->region,
                    'notes' => $place->historical_notes,
                ],
            ];
        }

        return [
            'type' => 'FeatureCollection',
            'features' => $features,
        ];
    }

    /**
     * Compute chronological trajectory and GeoJSON LineString for a narrator.
     */
    public function getNarratorTrajectory(int $narratorId): array
    {
        $narrator = CorpusNarrator::find($narratorId);
        $name = $narrator ? ($narrator->name ?? "Narrator #{$narratorId}") : "Narrator #{$narratorId}";

        $trajectories = NarratorTrajectory::where('narrator_id', $narratorId)
            ->with('place')
            ->orderBy('year_hijri_start')
            ->get();

        $coords = [];
        $stops = [];

        foreach ($trajectories as $t) {
            if ($t->place && $t->place->latitude && $t->place->longitude) {
                $coords[] = [$t->place->longitude, $t->place->latitude];
                $stops[] = [
                    'place_name_ar' => $t->place->canonical_name_ar,
                    'place_name_en' => $t->place->canonical_name_en,
                    'region' => $t->place->region,
                    'type' => $t->trajectory_type,
                    'year_start' => $t->year_hijri_start,
                    'year_end' => $t->year_hijri_end,
                    'is_inferred' => $t->is_inferred,
                    'evidence' => $t->evidence_text,
                ];
            }
        }

        // Fallback to corpus.narrator_geo_ext (23.6K iqama + 4.2K death_place records in hadiths_v4)
        if (empty($stops)) {
            foreach ($this->getCorpusGeoFallback($narratorId) as $fb) {
                $coords[] = [$fb['lng'], $fb['lat']];
                $stops[] = [
                    'place_name_ar' => $fb['place_name_ar'],
                    'place_name_en' => $fb['place_name_en'],
                    'region' => $fb['region'],
                    'type' => $fb['type'],
                    'year_start' => $fb['year_start'],
                    'year_end' => $fb['year_end'],
                    'is_inferred' => $fb['is_inferred'],
                    'evidence' => $fb['evidence'],
                ];
            }
        }

        $geoJson = [
            'type' => 'Feature',
            'geometry' => [
                'type' => count($coords) > 1 ? 'LineString' : (count($coords) === 1 ? 'Point' : 'GeometryCollection'),
                'coordinates' => count($coords) > 1 ? $coords : ($coords[0] ?? []),
            ],
            'properties' => [
                'narrator_id' => $narratorId,
                'name' => $name,
                'total_stops' => count($stops),
            ],
        ];

        return [
            'narrator_id' => $narratorId,
            'name' => $name,
            'total_trajectory_points' => count($stops),
            'stops' => $stops,
            'geojson' => $geoJson,
        ];
    }

    /**
     * Compute geographical transmission arc between centers for a chain of narrators.
     */
    public function getChainGeographicFlow(array $narratorIds): array
    {
        $flow = [];
        $lineCoords = [];

        foreach ($narratorIds as $nid) {
            // Find most prominent location (death or residence)
            $traj = NarratorTrajectory::where('narrator_id', $nid)
                ->with('place')
                ->orderByRaw("CASE WHEN trajectory_type = 'death' THEN 1 WHEN trajectory_type = 'residence' THEN 2 ELSE 3 END")
                ->first();

            if ($traj && $traj->place) {
                $flow[] = [
                    'narrator_id' => $nid,
                    'place_name_en' => $traj->place->canonical_name_en,
                    'place_name_ar' => $traj->place->canonical_name_ar,
                    'region' => $traj->place->region,
                    'coordinates' => [$traj->place->longitude, $traj->place->latitude],
                ];
                $lineCoords[] = [$traj->place->longitude, $traj->place->latitude];
            } else {
                $fb = $this->getCorpusGeoFallback((int) $nid);
                if (!empty($fb)) {
                    $pick = $fb[0];
                    $flow[] = [
                        'narrator_id' => $nid,
                        'place_name_en' => $pick['place_name_en'],
                        'place_name_ar' => $pick['place_name_ar'],
                        'region' => $pick['region'],
                        'coordinates' => [$pick['lng'], $pick['lat']],
                    ];
                    $lineCoords[] = [$pick['lng'], $pick['lat']];
                }
            }
        }

        return [
            'narrator_count' => count($narratorIds),
            'located_nodes' => count($flow),
            'geographic_flow' => $flow,
            'geojson_path' => [
                'type' => 'Feature',
                'geometry' => [
                    'type' => 'LineString',
                    'coordinates' => $lineCoords,
                ],
                'properties' => [
                    'description' => 'Geographical transmission flow across Islamic centers',
                ],
            ],
        ];
    }
}
