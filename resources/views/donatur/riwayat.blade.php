@extends('layout.donatur')

@section('judul', 'Riwayat Donasi - WeCare')

@section('konten')
    <style>
        .wc-riwayat-table td,
        .wc-riwayat-table th {
            overflow-wrap: break-word;
            vertical-align: top;
        }

        .wc-riwayat-wrap {
            overflow-wrap: anywhere;
        }

        .wc-riwayat-col-campaign {
            max-width: 280px;
        }

        .wc-riwayat-col-detail {
            max-width: 340px;
        }

        .wc-riwayat-meta {
            color: #55493D;
        }

        .wc-riwayat-schedule-confirmed {
            color: #2D5A3C;
            font-weight: 600;
        }

        .wc-riwayat-schedule-warning {
            color: #7A4B00;
            font-weight: 500;
        }

        .wc-riwayat-badge-neutral {
            background-color: #525860;
            color: #FFFFFF;
        }

        [data-bs-theme="dark"] .wc-riwayat-meta {
            color: #D8D1C9;
        }

        [data-bs-theme="dark"] .wc-riwayat-schedule-confirmed {
            color: #9BD4A4;
        }

        [data-bs-theme="dark"] .wc-riwayat-schedule-warning {
            color: #F6C96B;
        }

        [data-bs-theme="dark"] .wc-riwayat-badge-neutral {
            background-color: #5C636A;
            color: #FFFFFF;
        }

        @media (max-width: 991.98px) {
            .wc-riwayat-card {
                padding: .75rem !important;
            }

            .wc-riwayat-table-wrap {
                max-width: 100%;
                overflow-x: auto;
                -webkit-overflow-scrolling: touch;
            }

            .wc-riwayat-table {
                min-width: 680px;
            }

            .wc-riwayat-col-campaign {
                min-width: 190px;
                max-width: 230px;
            }

            .wc-riwayat-col-detail {
                min-width: 230px;
                max-width: 270px;
            }

            .wc-riwayat-pagination .pagination {
                flex-wrap: wrap;
                justify-content: center;
                gap: .25rem;
            }
        }
    </style>

    <h4 class="fw-bold mb-4">Riwayat Donasi</h4>

    <div class="wc-card p-3 wc-riwayat-card">
        <div class="table-responsive wc-riwayat-table-wrap">
            <table class="table align-middle mb-0 wc-riwayat-table">
                <thead>
                    <tr class="text-secondary small text-uppercase">
                        <th>Campaign</th>
                        <th>Jenis</th>
                        <th>Detail</th>
                        <th>Status</th>
                        <th>Tanggal</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($historyRows as $row)
                        <tr data-role="history-row">
                            <td class="wc-riwayat-col-campaign wc-riwayat-wrap">
                                @if ($row['campaign_url'] !== null)
                                    <a href="{{ $row['campaign_url'] }}" class="fw-semibold wc-riwayat-wrap">{{ $row['campaign_title'] }}</a>
                                @else
                                    <span class="fw-semibold wc-riwayat-wrap">{{ $row['campaign_title'] }}</span>
                                @endif

                                @if ($row['money_kind_label'] !== null)
                                    <span class="small wc-riwayat-meta d-block mt-1">{{ $row['money_kind_label'] }}</span>
                                @endif
                            </td>
                            <td class="text-nowrap">{{ $row['jenis_label'] }}</td>
                            <td class="wc-riwayat-col-detail">
                                @if ($row['is_money'])
                                    <span class="fw-semibold text-nowrap">{{ $row['nominal_formatted'] }}</span>

                                    @if ($row['recurring_schedule'] !== null)
                                        @php
                                            $sched = $row['recurring_schedule'];
                                            $schedClass = match ($sched['tone'] ?? 'muted') {
                                                'confirmed' => 'wc-riwayat-schedule-confirmed',
                                                'warning' => 'wc-riwayat-schedule-warning',
                                                default => 'wc-riwayat-meta',
                                            };
                                        @endphp
                                        <span class="small {{ $schedClass }} d-block mt-1" data-role="recurring-schedule">
                                            {{ $sched['text'] }}
                                        </span>
                                        @if (!empty($sched['note']))
                                            <span class="small wc-riwayat-meta d-block" data-role="recurring-schedule-note">
                                                {{ $sched['note'] }}
                                            </span>
                                        @endif
                                    @endif
                                @elseif ($row['is_goods'])
                                    <span>{{ $row['goods_summary'] }}</span>

                                    @php $delivery = $row['delivery'] ?? null; @endphp
                                    @if (is_array($delivery))
                                        <span class="small wc-riwayat-meta d-block mt-1" data-role="delivery-method">
                                            {{ $delivery['method_label'] }}
                                        </span>

                                        @if (!empty($delivery['has_shipment']))
                                            <span class="small wc-riwayat-meta d-block wc-riwayat-wrap" data-role="shipment-courier-awb">
                                                {{ $delivery['courier_label'] }} &middot; Resi: {{ $delivery['awb_label'] }}
                                            </span>
                                            @if (!empty($delivery['quotation_summary']))
                                                <span class="small wc-riwayat-meta d-block wc-riwayat-wrap" data-role="shipment-quotation">
                                                    {{ $delivery['quotation_summary'] }}
                                                </span>
                                            @endif
                                            <span class="small wc-riwayat-meta d-block" data-role="shipment-status">
                                                {{ $delivery['transport_status_label'] }}
                                            </span>
                                            <span class="small wc-riwayat-meta d-block" data-role="shipment-tracking-time">
                                                {{ $delivery['tracking_updated_label'] }}
                                            </span>
                                        @elseif (!empty($delivery['missing_shipment_note']))
                                            <span class="small wc-riwayat-meta d-block" data-role="shipment-missing">
                                                {{ $delivery['missing_shipment_note'] }}
                                            </span>
                                        @endif
                                    @endif
                                @else
                                    <span class="small wc-riwayat-meta">-</span>
                                @endif
                            </td>
                            <td>
                                <span class="badge {{ $row['status_badge_class'] }}" data-role="donation-status">
                                    {{ $row['status_label'] }}
                                </span>
                                @if (!empty($row['receipt_note']))
                                    @php
                                        $receiptClass = ($row['receipt_note_tone'] ?? 'muted') === 'warning'
                                            ? 'wc-riwayat-schedule-warning'
                                            : 'wc-riwayat-meta';
                                    @endphp
                                    <span class="small {{ $receiptClass }} d-block mt-1" data-role="receipt-note">
                                        {{ $row['receipt_note'] }}
                                    </span>
                                @endif
                            </td>
                            <td class="small wc-riwayat-meta text-nowrap" data-role="donation-created-at">
                                <span>{{ $row['created_date_wib'] }}</span>
                                @if (!empty($row['created_time_wib']))
                                    <span class="d-block">{{ $row['created_time_wib'] }}</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="text-center text-secondary py-4">Belum ada riwayat donasi.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="d-flex justify-content-center mt-4 wc-riwayat-pagination">
        {{ $riwayat->links() }}
    </div>

@endsection
