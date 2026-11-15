<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Models\BirdType;
use App\Models\VisitReport;
use App\Services\VisitObservations\VisitReportGroupMetricsResolver;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

final class ReportCurrentSituationAndConclusionsBuilder
{
    public function __construct(
        private readonly VisitReportGroupMetricsResolver $observationMetricsResolver,
    ) {}

    /**
     * @param  Collection<int, VisitReport>  $periodVisitReports
     * @param  Collection<int, VisitReport>  $historicalVisitReports
     * @return list<array{nombre_comun: string, descripcion: string, poblacion_inicial: int}>
     */
    public function initialPopulationEntries(Collection $periodVisitReports, Collection $historicalVisitReports): array
    {
        if ($periodVisitReports instanceof EloquentCollection && $periodVisitReports->isNotEmpty()) {
            $periodVisitReports->loadMissing(['visit', 'birdType']);
        }

        if ($historicalVisitReports instanceof EloquentCollection && $historicalVisitReports->isNotEmpty()) {
            $historicalVisitReports->loadMissing(['visit', 'birdType']);
        }

        $baselineReports = $this->baselineReports($periodVisitReports, $historicalVisitReports);

        if ($baselineReports->isEmpty()) {
            return [
                [
                    'nombre_comun' => 'Paloma doméstica',
                    'descripcion' => 'Columba livia',
                    'poblacion_inicial' => 0,
                ],
            ];
        }

        return $this->quantitiesByBirdType($baselineReports)
            ->map(fn (array $entry): array => [
                ...$this->birdTypeParts($entry['bird_type']),
                'poblacion_inicial' => $entry['quantity'],
            ])
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, VisitReport>  $periodVisitReports
     * @param  Collection<int, VisitReport>  $historicalVisitReports
     * @return array{
     *     population_entries: list<array{quantity: int, name: string, scientific_name: string}>,
     *     reduction_percentage: string|null,
     *     falconry_captures: list<array{quantity: int, name: string, scientific_name: string}>,
     *     trap_captures: list<array{quantity: int, name: string, scientific_name: string}>,
     *     nests_removed: int,
     *     captures_total: int
     * }
     */
    public function build(Collection $periodVisitReports, Collection $historicalVisitReports): array
    {
        if ($periodVisitReports instanceof EloquentCollection && $periodVisitReports->isNotEmpty()) {
            $periodVisitReports->loadMissing(['visit', 'birdType']);
        }

        if ($historicalVisitReports instanceof EloquentCollection && $historicalVisitReports->isNotEmpty()) {
            $historicalVisitReports->loadMissing(['visit', 'birdType']);
        }

        $baselineReports = $this->baselineReports($periodVisitReports, $historicalVisitReports);
        $birdTypes = $this->birdTypesFromReports($periodVisitReports, $historicalVisitReports);
        $lastCountedDayReports = $this->lastCountedVisitDayReports($periodVisitReports);
        $initialQuantity = $this->totalQuantity($baselineReports);
        $finalQuantity = $this->totalQuantity($lastCountedDayReports);

        return [
            'population_entries' => $this->populationEntries($lastCountedDayReports, $birdTypes),
            'reduction_percentage' => $lastCountedDayReports->isEmpty()
                ? null
                : $this->reductionPercentage($initialQuantity, $finalQuantity),
            'falconry_captures' => $this->captureEntries($periodVisitReports, $birdTypes, falconry: true),
            'trap_captures' => $this->captureEntries($periodVisitReports, $birdTypes, falconry: false),
            'nests_removed' => $this->nestsRemovedCount($periodVisitReports),
            'captures_total' => $this->capturesTotalCount($periodVisitReports),
        ];
    }

    /**
     * @param  Collection<int, VisitReport>  $periodVisitReports
     * @param  Collection<int, VisitReport>  $historicalVisitReports
     * @return Collection<int, VisitReport>
     */
    private function baselineReports(Collection $periodVisitReports, Collection $historicalVisitReports): Collection
    {
        $combined = $historicalVisitReports->isNotEmpty()
            ? $historicalVisitReports
            : $periodVisitReports;

        return $this->firstVisitDayReports($combined);
    }

    /**
     * La linea base es el primer dia con al menos un conteo real: un dia en el
     * que no se pudo contar nada no sirve como referencia de poblacion inicial.
     *
     * @param  Collection<int, VisitReport>  $visitReports
     * @return Collection<int, VisitReport>
     */
    private function firstVisitDayReports(Collection $visitReports): Collection
    {
        foreach ($this->sortedVisitDayKeys($visitReports) as $dayKey) {
            $dayReports = $this->reportsForDay($visitReports, $dayKey);

            if ($this->onlyCounted($dayReports)->isNotEmpty()) {
                return $dayReports;
            }
        }

        return collect();
    }

    /**
     * La poblacion al cierre es la del ultimo dia del periodo con al menos un
     * conteo real, simetrica a la linea base del primer dia.
     *
     * @param  Collection<int, VisitReport>  $visitReports
     * @return Collection<int, VisitReport>
     */
    private function lastCountedVisitDayReports(Collection $visitReports): Collection
    {
        foreach (array_reverse($this->sortedVisitDayKeys($visitReports)) as $dayKey) {
            $dayReports = $this->reportsForDay($visitReports, $dayKey);

            if ($this->onlyCounted($dayReports)->isNotEmpty()) {
                return $dayReports;
            }
        }

        return collect();
    }

    /**
     * @param  Collection<int, VisitReport>  $visitReports
     * @return list<string>
     */
    private function sortedVisitDayKeys(Collection $visitReports): array
    {
        $dayKeys = $visitReports
            ->map(function (VisitReport $report): ?string {
                $visitDate = $report->visit?->date_init;

                if ($visitDate === null) {
                    return null;
                }

                return CarbonImmutable::parse($visitDate)->toDateString();
            })
            ->filter()
            ->unique()
            ->values()
            ->all();

        sort($dayKeys);

        return $dayKeys;
    }

    /**
     * @param  Collection<int, VisitReport>  $visitReports
     * @return Collection<int, VisitReport>
     */
    private function reportsForDay(Collection $visitReports, string $dayKey): Collection
    {
        return $visitReports
            ->filter(function (VisitReport $report) use ($dayKey): bool {
                $visitDate = $report->visit?->date_init;

                if ($visitDate === null) {
                    return false;
                }

                return CarbonImmutable::parse($visitDate)->toDateString() === $dayKey;
            })
            ->values();
    }

    /**
     * @param  Collection<int, VisitReport>  $visitReports
     */
    private function totalQuantity(Collection $visitReports): int
    {
        return (int) $this->onlyCounted($visitReports)->sum('quantity');
    }

    /**
     * Los conteos no realizados no aportan cero: quedan fuera de todo agregado.
     *
     * @param  Collection<int, VisitReport>  $visitReports
     * @return Collection<int, VisitReport>
     */
    private function onlyCounted(Collection $visitReports): Collection
    {
        return $visitReports->filter(fn (VisitReport $report): bool => $report->wasCounted());
    }

    /**
     * @param  Collection<int, VisitReport>  $lastCountedDayReports
     * @param  Collection<int, BirdType>  $birdTypes
     * @return list<array{quantity: int, name: string, scientific_name: string}>
     */
    private function populationEntries(Collection $lastCountedDayReports, Collection $birdTypes): array
    {
        if ($birdTypes->isEmpty()) {
            return [];
        }

        $quantitiesByBirdType = $this->quantitiesByBirdType($lastCountedDayReports)
            ->keyBy(fn (array $entry): int => (int) $entry['bird_type']->getKey());

        return $birdTypes
            ->map(function (BirdType $birdType) use ($quantitiesByBirdType): array {
                $quantityEntry = $quantitiesByBirdType->get((int) $birdType->getKey());
                $quantity = (int) ($quantityEntry['quantity'] ?? 0);

                return [
                    'quantity' => $quantity,
                    'name' => $this->birdNameForQuantity($birdType, $quantity),
                    'scientific_name' => $this->birdTypeParts($birdType)['descripcion'],
                ];
            })
            ->values()
            ->all();
    }

    private function reductionPercentage(int $initialQuantity, int $periodQuantity): ?string
    {
        if ($initialQuantity <= 0) {
            return null;
        }

        $reduction = (($initialQuantity - $periodQuantity) / $initialQuantity) * 100;

        return number_format(max(0, $reduction), 2, '.', '');
    }

    /**
     * @param  Collection<int, VisitReport>  $periodVisitReports
     * @param  Collection<int, BirdType>  $birdTypes
     * @return list<array{quantity: int, name: string, scientific_name: string}>
     */
    private function captureEntries(Collection $periodVisitReports, Collection $birdTypes, bool $falconry): array
    {
        if ($birdTypes->isEmpty()) {
            return [];
        }

        return $birdTypes
            ->map(function (BirdType $birdType) use ($periodVisitReports, $falconry): array {
                $count = $this->captureCountForBirdType($periodVisitReports, $birdType, $falconry);

                return [
                    'quantity' => $count,
                    'name' => $this->birdNameForQuantity($birdType, $count),
                    'scientific_name' => trim((string) ($birdType->scientific_name ?? '')),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, VisitReport>  $periodVisitReports
     */
    private function captureCountForBirdType(Collection $periodVisitReports, BirdType $birdType, bool $falconry): int
    {
        $total = 0;

        foreach ($periodVisitReports->where('bird_type_id', $birdType->getKey())->groupBy('visit_id') as $visitGroup) {
            $metrics = $this->observationMetricsResolver->resolve($visitGroup);

            $total += $falconry ? $metrics->capturesFalconry : $metrics->capturesTrap;
        }

        return $total;
    }

    /**
     * @param  Collection<int, VisitReport>  $periodVisitReports
     */
    private function nestsRemovedCount(Collection $periodVisitReports): int
    {
        $total = 0;

        foreach ($periodVisitReports->groupBy('visit_id') as $visitGroup) {
            $total += $this->observationMetricsResolver->resolve($visitGroup)->nestsRemoved;
        }

        return $total;
    }

    /**
     * @param  Collection<int, VisitReport>  $periodVisitReports
     */
    private function capturesTotalCount(Collection $periodVisitReports): int
    {
        $total = 0;

        foreach ($periodVisitReports->groupBy('visit_id') as $visitGroup) {
            $metrics = $this->observationMetricsResolver->resolve($visitGroup);

            $total += $metrics->capturesFalconry + $metrics->capturesTrap;
        }

        return $total;
    }

    /**
     * @param  Collection<int, VisitReport>  $periodVisitReports
     */
    /**
     * @param  Collection<int, VisitReport>  $periodVisitReports
     * @param  Collection<int, VisitReport>  $historicalVisitReports
     * @return Collection<int, BirdType>
     */
    private function birdTypesFromReports(Collection $periodVisitReports, Collection $historicalVisitReports): Collection
    {
        return $periodVisitReports
            ->merge($historicalVisitReports)
            ->map(fn (VisitReport $report): ?BirdType => $report->birdType)
            ->filter()
            ->unique(fn (BirdType $birdType): int => (int) $birdType->getKey())
            ->sortBy('name')
            ->values();
    }

    /**
     * @param  Collection<int, VisitReport>  $visitReports
     * @return Collection<int, array{bird_type: BirdType, quantity: int}>
     */
    private function quantitiesByBirdType(Collection $visitReports): Collection
    {
        return $this->onlyCounted($visitReports)
            ->groupBy('bird_type_id')
            ->sortKeys()
            ->map(function (Collection $group): ?array {
                $birdType = $group->first()?->birdType;

                if ($birdType === null) {
                    return null;
                }

                return [
                    'bird_type' => $birdType,
                    'quantity' => (int) $group->sum('quantity'),
                ];
            })
            ->filter()
            ->values();
    }

    /**
     * @return array{nombre_comun: string, descripcion: string}
     */
    private function birdTypeParts(BirdType $birdType): array
    {
        return [
            'nombre_comun' => trim((string) $birdType->common_name),
            'descripcion' => trim((string) ($birdType->scientific_name ?? '')),
        ];
    }

    private function birdTypeLabel(BirdType $birdType): string
    {
        return $birdType->labelWithScientific();
    }

    private function birdNameForQuantity(BirdType $birdType, int $quantity): string
    {
        return $birdType->labelForPdf($quantity);
    }
}
