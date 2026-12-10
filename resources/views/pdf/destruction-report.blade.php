@php($isEventloketData = $report->type === \App\Enums\DestructionReportType::EventloketData)
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="utf-8">
    <title>{{ $isEventloketData ? __('pdf/destruction-report.eventloket_data.title') : __('pdf/destruction-report.title') }} {{ $report->batch_number }}</title>
    <style>
        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 11px;
            color: #1f2937;
        }

        h1 {
            font-size: 18px;
            margin-bottom: 0;
        }

        h2 {
            font-size: 13px;
            margin-top: 24px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 8px;
        }

        /* Fixed layout with set column widths, so a long value wraps inside
           its own column instead of pushing the table off the page. */
        table.items {
            table-layout: fixed;
        }

        th, td {
            border: 1px solid #d1d5db;
            padding: 4px 6px;
            text-align: left;
            vertical-align: top;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }

        /* A selectielijst reference is a URL without spaces; let it break
           anywhere so it stays within its column. */
        .reference {
            font-size: 8px;
            color: #4b5563;
            word-break: break-all;
        }

        .selectielijst-procestype {
            font-size: 9px;
            color: #4b5563;
        }

        th {
            background-color: #f3f4f6;
        }

        .meta td {
            border: none;
            padding: 2px 6px 2px 0;
        }

        .meta td:first-child {
            font-weight: bold;
            width: 220px;
        }
    </style>
</head>
<body>
    <h1>{{ $isEventloketData ? __('pdf/destruction-report.eventloket_data.title') : __('pdf/destruction-report.title') }}</h1>
    <p>{{ $isEventloketData ? __('pdf/destruction-report.eventloket_data.intro') : __('pdf/destruction-report.intro') }}</p>

    <table class="meta">
        <tr>
            <td>{{ __('pdf/destruction-report.fields.batch_number') }}</td>
            <td>{{ $report->batch_number }}</td>
        </tr>
        <tr>
            <td>{{ __('pdf/destruction-report.fields.municipality') }}</td>
            <td>{{ $report->municipality->name }}</td>
        </tr>
        <tr>
            <td>{{ __('pdf/destruction-report.fields.destruction_date') }}</td>
            <td>{{ $report->destruction_date->format('d-m-Y H:i') }}</td>
        </tr>
        <tr>
            <td>{{ __('pdf/destruction-report.fields.destruction_method') }}</td>
            <td>{{ $report->destruction_method }}</td>
        </tr>
        @if($report->coordinator_name)
            <tr>
                <td>{{ __('pdf/destruction-report.fields.coordinator') }}</td>
                <td>{{ $report->coordinator_name }}@if($report->coordinator_function) ({{ $report->coordinator_function }})@endif</td>
            </tr>
        @endif
        <tr>
            <td>{{ __('pdf/destruction-report.fields.counts') }}</td>
            <td>
                @if($isEventloketData)
                    {{ trans_choice('pdf/destruction-report.eventloket_data.counts_value', $report->total_count, ['total' => $report->total_count]) }}
                @else
                    {{ trans_choice('pdf/destruction-report.fields.counts_value', $report->total_count, ['total' => $report->total_count, 'deleted' => $report->deleted_count, 'skipped' => $report->skipped_count, 'failed' => $report->failed_count]) }}
                @endif
            </td>
        </tr>
    </table>

    <h2>{{ $isEventloketData ? __('pdf/destruction-report.eventloket_data.items_heading') : __('pdf/destruction-report.items_heading') }}</h2>

    @if($isEventloketData)
        <table class="items">
            <thead>
                <tr>
                    <th style="width: 18%;">{{ __('pdf/destruction-report.columns.zaaknummer') }}</th>
                    <th style="width: 22%;">{{ __('pdf/destruction-report.columns.zaaktype') }}</th>
                    <th style="width: 18%;">{{ __('pdf/destruction-report.fields.connection') }}</th>
                    <th style="width: 14%;">{{ __('pdf/destruction-report.fields.destroyed_at') }}</th>
                    <th style="width: 28%;">{{ __('pdf/destruction-report.columns.data_object_status') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($report->items as $item)
                    <tr>
                        <td>{{ $item['zaaknummer'] }}</td>
                        <td>{{ $item['zaaktype'] }}</td>
                        <td>{{ $item['zgw_connection'] }}</td>
                        <td>{{ \App\Support\Archiving\DestructionReportFormatter::dateTime($item['destroyed_at'] ?? null) }}</td>
                        {{-- Reports written before the status was recorded have no value here. --}}
                        <td>{{ \App\Enums\DataObjectDestructionStatus::tryFrom((string) ($item['data_object_status'] ?? ''))?->getLabel() }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @else
        <table class="items">
            <thead>
                <tr>
                    <th style="width: 13%;">{{ __('pdf/destruction-report.columns.zaaknummer') }}</th>
                    <th style="width: 16%;">{{ __('pdf/destruction-report.columns.zaaktype') }}</th>
                    <th style="width: 17%;">{{ __('pdf/destruction-report.columns.naam_evenement') }}</th>
                    <th style="width: 18%;">{{ __('pdf/destruction-report.columns.grondslag') }}</th>
                    <th style="width: 11%;">{{ __('pdf/destruction-report.columns.bewaartermijn') }}</th>
                    <th style="width: 13%;">{{ __('pdf/destruction-report.columns.archiefactiedatum') }}</th>
                    <th style="width: 12%;">{{ __('pdf/destruction-report.columns.status') }}</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($report->items as $item)
                    <tr>
                        <td>{{ $item['zaaknummer'] }}</td>
                        <td>{{ $item['zaaktype'] }}</td>
                        <td>{{ $item['naam_evenement'] }}</td>
                        <td>
                            {{ $item['selectielijst_categorie'] }}
                            {{-- The readable reference is a snapshot taken when the zaak was added to the list.
                                 Items without one (older reports, or a lookup that failed) show the URL instead. --}}
                            @if(! empty($item['selectielijst_resultaat_nummer']))
                                <br><span class="selectielijst">{{ __('pdf/destruction-report.selectielijst.resultaat', ['nummer' => $item['selectielijst_resultaat_nummer'], 'naam' => $item['selectielijst_resultaat_naam'] ?? '']) }}</span>
                                @if(! empty($item['selectielijst_procestype_nummer']))
                                    <br><span class="selectielijst-procestype">{{ empty($item['selectielijst_procestype_jaar'])
                                        ? __('pdf/destruction-report.selectielijst.procestype', ['nummer' => $item['selectielijst_procestype_nummer'], 'naam' => $item['selectielijst_procestype_naam'] ?? ''])
                                        : __('pdf/destruction-report.selectielijst.procestype_met_jaar', ['nummer' => $item['selectielijst_procestype_nummer'], 'naam' => $item['selectielijst_procestype_naam'] ?? '', 'jaar' => $item['selectielijst_procestype_jaar']]) }}</span>
                                @endif
                            @elseif(! empty($item['selectielijstklasse']))
                                <br><span class="reference">{{ $item['selectielijstklasse'] }}</span>
                            @endif
                        </td>
                        <td>{{ \App\Support\Archiving\DestructionReportFormatter::duration($item['bewaartermijn'] ?? null) }}</td>
                        <td>{{ \App\Support\Archiving\DestructionReportFormatter::date($item['archiefactiedatum'] ?? null) }}</td>
                        <td>{{ __("enums/destruction_item_status.{$item['status']}.label") }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</body>
</html>
