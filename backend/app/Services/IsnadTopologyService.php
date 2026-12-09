<?php

namespace App\Services;

use App\Models\Corpus\CorpusSanad;
use Illuminate\Support\Facades\DB;

class IsnadTopologyService
{
    /**
     * Reconstruct ordered narrator rows for a sanad using told_by_id adjacency
     * (author -> shaykh -> ... -> companion), falling back to id order if incomplete.
     */
    private function orderSanadNodes($rawNodes): array
    {
        $items = $rawNodes->values()->all();
        if (count($items) <= 1) {
            return $items;
        }

        // Map narrator_id -> node item and track which narrator_ids appear as told_by_id (teachers)
        $byNarrator = [];
        $referencedAsTeacher = [];
        foreach ($items as $item) {
            if (!isset($byNarrator[$item->narrator_id])) {
                $byNarrator[$item->narrator_id] = $item;
            }
            if (!empty($item->told_by_id)) {
                $referencedAsTeacher[$item->told_by_id] = true;
            }
        }

        // Head of chain (book author / lowest student) is not referenced as anyone's told_by_id
        $heads = array_values(array_filter($items, fn($it) => !isset($referencedAsTeacher[$it->narrator_id])));
        if (count($heads) === 1 && !empty($heads[0]->told_by_id)) {
            $ordered = [];
            $visited = [];
            $curr = $heads[0];
            while ($curr !== null && !isset($visited[$curr->narrator_id])) {
                $ordered[] = $curr;
                $visited[$curr->narrator_id] = true;
                $nextId = $curr->told_by_id;
                $curr = ($nextId && isset($byNarrator[$nextId])) ? $byNarrator[$nextId] : null;
            }
            if (count($ordered) === count($items)) {
                return $ordered;
            }
        }

        // Fallback: sort by explicit order column or primary key id
        usort($items, fn($a, $b) => ($a->order_in_chain ?? $a->order ?? $a->id) <=> ($b->order_in_chain ?? $b->order ?? $b->id));
        return $items;
    }

    /**
     * Parse integer Hijri year from corpus.narrators.deathdate string as fallback.
     */
    private function parseHijriYear(?string $raw): ?int
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }
        return preg_match('/\b(\d{1,4})\b/', $raw, $m) ? (int) $m[1] : null;
    }

    /**
     * Build topological transmission DAG and detect Madar al-Isnad (Common Link).
     * Supports both database sanad IDs and custom narrator chains.
     */
    public function analyzeChains(array $sanadIds = [], array $customChains = [], string $chainDirection = 'author_to_source'): array
    {
        $nodes = []; // narrator_id => node data
        $edges = []; // source_id -> target_id => count
        $chains = [];

        // 1. Process Database Sanads if provided
        if (!empty($sanadIds)) {
            $sanads = CorpusSanad::whereIn('id', $sanadIds)
                ->with(['narratorNodes.narrator', 'narratorNodes.connectorVariant'])
                ->get();

            // Batch-load parsed birth_year / death_year from corpus.narrator_geo_ext (zero N+1)
            $allNarratorIds = $sanads->flatMap(fn($s) => $s->narratorNodes->pluck('narrator_id'))->unique()->values()->all();
            $geoMap = [];
            if (!empty($allNarratorIds)) {
                try {
                    $geoRows = DB::connection('pgsql_corpus')
                        ->table('narrator_geo_ext')
                        ->whereIn('narrator_id', $allNarratorIds)
                        ->get(['narrator_id', 'birth_year', 'death_year']);
                    foreach ($geoRows as $g) {
                        $geoMap[$g->narrator_id] = $g;
                    }
                } catch (\Throwable $e) {
                    // Graceful fallback if narrator_geo_ext is absent in a minimal test DB
                }
            }

            foreach ($sanads as $sanad) {
                $orderedNodes = $this->orderSanadNodes($sanad->narratorNodes);

                $chainNarratorIds = [];

                for ($i = 0; $i < count($orderedNodes); $i++) {
                    $item = $orderedNodes[$i];
                    $nid = $item->narrator_id;
                    $narrator = $item->narrator;
                    $name = $narrator ? ($narrator->name ?? "Narrator #{$nid}") : "Narrator #{$nid}";
                    $geo = $geoMap[$nid] ?? null;

                    if (!isset($nodes[$nid])) {
                        $nodes[$nid] = [
                            'id' => $nid,
                            'name' => $name,
                            'tabaqah' => $narrator?->tabaqah,
                            'rutba' => $narrator?->rutba,
                            'birth_year' => $geo->birth_year ?? $this->parseHijriYear($narrator?->birthdate ?? null),
                            'death_year' => $geo->death_year ?? $narrator?->death_year ?? $this->parseHijriYear($narrator?->deathdate ?? null),
                            'in_degree' => 0,
                            'out_degree' => 0,
                            'frequency' => 0,
                        ];
                    }

                    $nodes[$nid]['frequency']++;
                    $chainNarratorIds[] = $nid;
                }

                // In CorpusSanad, nodes ordered by ID typically proceed Author -> Sheikh -> ... -> Companion.
                // Chronological flow of transmission: Companion -> Successor -> ... -> Author.
                $chronological = array_reverse($chainNarratorIds);
                if (!empty($chronological)) {
                    $chains[] = [
                        'sanad_id' => $sanad->id,
                        'path' => $chronological,
                    ];
                }
            }
        }

        // 2. Process Custom Chains if provided
        if (!empty($customChains)) {
            foreach ($customChains as $idx => $chain) {
                $chainNarratorIds = [];

                foreach ($chain as $narratorItem) {
                    if (is_array($narratorItem)) {
                        $nid = $narratorItem['id'] ?? (string)($narratorItem['name'] ?? uniqid());
                        $name = $narratorItem['name'] ?? "Narrator #{$nid}";
                        $tabaqah = $narratorItem['tabaqah'] ?? null;
                        $rutba = $narratorItem['rutba'] ?? null;
                        $deathYear = $narratorItem['death_year'] ?? null;
                    } else {
                        $nid = $narratorItem;
                        $name = is_string($narratorItem) ? $narratorItem : "Narrator #{$nid}";
                        $tabaqah = null;
                        $rutba = null;
                        $deathYear = null;
                    }

                    if (!isset($nodes[$nid])) {
                        $nodes[$nid] = [
                            'id' => $nid,
                            'name' => $name,
                            'tabaqah' => $tabaqah,
                            'rutba' => $rutba,
                            'death_year' => $deathYear,
                            'in_degree' => 0,
                            'out_degree' => 0,
                            'frequency' => 0,
                        ];
                    }

                    $nodes[$nid]['frequency']++;
                    $chainNarratorIds[] = $nid;
                }

                // If input was given from Author to Source (canonical isnad recitation), reverse to chronological
                $chronological = ($chainDirection === 'author_to_source') ? array_reverse($chainNarratorIds) : $chainNarratorIds;
                if (!empty($chronological)) {
                    $chains[] = [
                        'chain_index' => $idx + 1,
                        'path' => $chronological,
                    ];
                }
            }
        }

        // Build directed transmission edges
        foreach ($chains as $c) {
            $chronological = $c['path'];
            for ($k = 0; $k < count($chronological) - 1; $k++) {
                $u = $chronological[$k];     // Teacher / Earlier transmitter
                $v = $chronological[$k + 1]; // Student / Later receiver
                $edgeKey = "{$u}->{$v}";

                if (!isset($edges[$edgeKey])) {
                    $edges[$edgeKey] = [
                        'source' => $u,
                        'target' => $v,
                        'weight' => 0,
                    ];
                    $nodes[$u]['out_degree']++;
                    $nodes[$v]['in_degree']++;
                }
                $edges[$edgeKey]['weight']++;
            }
        }

        // Detect Common Links (Madar) & Partial Common Links
        $totalChains = count($chains);
        $candidates = [];

        foreach ($nodes as $nid => $data) {
            // A node is a Common Link candidate if out_degree >= 2 or frequency spans multiple chains
            $branchingRatio = $data['in_degree'] > 0 ? ($data['out_degree'] / $data['in_degree']) : $data['out_degree'];
            $chainCoverage = $totalChains > 0 ? ($data['frequency'] / $totalChains) : 0;

            $score = ($data['out_degree'] * 2.0) + ($chainCoverage * 3.0);

            if ($data['in_degree'] >= 1 && ($data['out_degree'] >= 2 || ($chainCoverage >= 0.7 && $totalChains >= 2))) {
                $candidates[$nid] = [
                    'narrator_id' => $nid,
                    'name' => $data['name'],
                    'out_degree' => $data['out_degree'],
                    'in_degree' => $data['in_degree'],
                    'branching_ratio' => round($branchingRatio, 2),
                    'chain_coverage' => round($chainCoverage * 100, 1),
                    'centrality_score' => round($score, 2),
                ];
            }
        }

        // Sort candidates by centrality score descending
        uasort($candidates, fn($a, $b) => $b['centrality_score'] <=> $a['centrality_score']);

        $primaryMadar = null;
        $partialMadars = [];

        $candList = array_values($candidates);
        if (!empty($candList)) {
            $primaryMadar = $candList[0];
            $nodes[$primaryMadar['narrator_id']]['role'] = 'primary_madar';

            for ($c = 1; $c < count($candList); $c++) {
                $partialMadars[] = $candList[$c];
                $nodes[$candList[$c]['narrator_id']]['role'] = 'partial_madar';
            }
        }

        // Package Cytoscape.js graph elements
        $cyElements = [
            'nodes' => [],
            'edges' => [],
        ];

        foreach ($nodes as $nid => $d) {
            $role = $d['role'] ?? ($d['in_degree'] === 0 ? 'source' : ($d['out_degree'] === 0 ? 'sink' : 'transmitter'));
            $cyElements['nodes'][] = [
                'data' => [
                    'id' => (string)$nid,
                    'label' => $d['name'],
                    'tabaqah' => $d['tabaqah'],
                    'role' => $role,
                    'frequency' => $d['frequency'],
                    'out_degree' => $d['out_degree'],
                    'in_degree' => $d['in_degree'],
                ],
            ];
        }

        foreach ($edges as $e) {
            $cyElements['edges'][] = [
                'data' => [
                    'id' => "e_{$e['source']}_{$e['target']}",
                    'source' => (string)$e['source'],
                    'target' => (string)$e['target'],
                    'weight' => $e['weight'],
                ],
            ];
        }

        return [
            'total_sanads_analyzed' => $totalChains,
            'total_unique_narrators' => count($nodes),
            'total_transmission_edges' => count($edges),
            'madar_al_isnad' => $primaryMadar,
            'partial_common_links' => $partialMadars,
            'chains' => array_map(fn($c) => [
                'path' => $c['path'],
                'narrators' => array_map(fn($id) => $nodes[$id]['name'] ?? (string)$id, $c['path']),
            ], $chains),
            'graph_topology' => [
                'nodes' => array_values($nodes),
                'edges' => array_values($edges),
                'cytoscape' => $cyElements,
            ],
        ];
    }
}
