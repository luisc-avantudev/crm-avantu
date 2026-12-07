<?php

namespace App\Domain\Analytics\Support;

use App\Domain\Analytics\Actions\AnalyticsQueries;
use App\Domain\Analytics\Actions\BuildIncrementalReport;
use Carbon\CarbonImmutable;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CSV exports of the analytics. Semicolon separated with a UTF-8 BOM, which is
 * what Excel in Spanish expects; numbers keep a dot as decimal separator.
 */
final class AnalyticsExport
{
    private const MONTHLY_COLUMNS = [
        'month' => 'Mes', 'orders' => 'Órdenes', 'revenue' => 'Ventas', 'active_customers' => 'Clientes activos', 'new_customers' => 'Clientes nuevos',
        'returning_customers' => 'Clientes que volvieron', 'repurchase_rate' => 'Tasa de recompra (%)', 'avg_days_between_purchases' => 'Días entre compras',
        'recurring_active_customers' => 'Clientes activos recurrentes', 'recovered_accounts' => 'Cuentas recuperadas',
        'recovered_after_reminder' => 'Recuperadas tras recordatorio', 'estimate_evaluated' => 'Compras evaluadas (precisión)',
        'estimate_mae_days' => 'Error medio de la fecha estimada (días)', 'estimate_within_tolerance' => 'Fechas acertadas (%)',
        'reminders_sent' => 'Recordatorios enviados', 'reminders_delivered' => 'Entregados', 'reminders_replied' => 'Respondidos', 'reminders_converted' => 'Convertidos',
    ];

    public function __construct(private readonly AnalyticsQueries $queries, private readonly BuildIncrementalReport $report) {}

    public function download(string $dataset, CarbonImmutable $from, CarbonImmutable $to): StreamedResponse
    {
        $rows = match ($dataset) {
            'monthly' => $this->monthly($from, $to),
            'cohorts' => $this->cohorts($from, $to),
            'transitions' => $this->transitions($from, $to),
            default => $this->incremental($from, $to),
        };
        $filename = "analitica-{$dataset}-{$from->format('Y-m')}-a-{$to->format('Y-m')}.csv";

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }
            fwrite($out, "\u{FEFF}");
            foreach ($rows as $row) {
                fputcsv($out, array_map(self::cell(...), $row), ';', '"', '');
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return list<list<mixed>> */
    private function monthly(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = [[...array_values(self::MONTHLY_COLUMNS), 'Ventas mes anterior', 'Ventas mismo mes año anterior']];
        foreach ($this->queries->monthly($from, $to) as $month) {
            $rows[] = [...array_map(fn (string $key) => $month[$key] ?? null, array_keys(self::MONTHLY_COLUMNS)),
                $month['previous_month']['revenue'] ?? null, $month['previous_year']['revenue'] ?? null];
        }

        return $rows;
    }

    /** @return list<list<mixed>> */
    private function cohorts(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = [['Cohorte (primera compra)', 'Clientes', 'Meses después', 'Clientes que compraron', 'Retención (%)', 'Órdenes', 'Ventas']];
        foreach ($this->queries->cohorts($from, $to) as $cohort) {
            foreach ($cohort['months'] as $month) {
                $rows[] = [$cohort['cohort'], $cohort['size'], $month['months_since'], $month['active_customers'], $month['retention'], $month['orders'], $month['revenue']];
            }
        }

        return $rows;
    }

    /** @return list<list<mixed>> */
    private function transitions(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $matrix = $this->queries->transitions($from, $to);
        $names = collect($matrix['segments'])->mapWithKeys(fn (array $segment) => [(string) $segment['id'] => $segment['name']]);
        $rows = [['Segmento al inicio del mes', 'Segmento al final del mes', 'Cuentas']];
        foreach ($matrix['cells'] as $cell) {
            $rows[] = [$names[(string) $cell['from']] ?? '', $names[(string) $cell['to']] ?? '', $cell['accounts']];
        }

        return $rows;
    }

    /** @return list<list<mixed>> */
    private function incremental(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $report = $this->report->handle($from, $to);
        $rows = [['Recorrido', 'Grupo de control (%)', 'Ventana de conversión (días)', 'Recordatorios enviados', 'Entregados', 'Respondidos', 'Convertidos',
            'Conversión con recordatorio (%)', 'Cuentas en control', 'Convertidos en control', 'Conversión en control (%)', 'Diferencia (puntos)',
            'Mejora relativa (%)', 'Conversiones incrementales', 'Ventas incrementales', 'Valor p', 'Muestra pequeña']];
        $line = fn (string $name, ?int $holdout, ?int $window, array $r) => [$name, $holdout, $window, $r['treatment']['units'], $r['treatment']['delivered'],
            $r['treatment']['replied'], $r['treatment']['converted'], $r['treatment']['conversion_rate'], $r['control']['units'], $r['control']['converted'],
            $r['control']['conversion_rate'], $r['lift_points'], $r['relative_lift'], $r['incremental_conversions'], $r['incremental_revenue'], $r['p_value'],
            $r['small_sample'] ? 'Sí' : 'No'];
        foreach ($report['journeys'] as $journey) {
            $rows[] = $line($journey['journey']['name'], $journey['journey']['holdout_percent'], $journey['journey']['conversion_window_days'], $journey);
        }
        $rows[] = $line('Total', null, null, $report['total']);

        return $rows;
    }

    private static function cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_float($value)) {
            return rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');
        }
        $text = (string) $value;

        // Neutralise spreadsheet formulas (CSV injection) in names typed by users.
        return preg_match('/^[=+\-@\t\r]/', $text) === 1 && ! is_numeric($text) ? "'".$text : $text;
    }
}
