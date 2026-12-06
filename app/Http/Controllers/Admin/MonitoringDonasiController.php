<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\MonitoringDonationQuery;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MonitoringDonasiController extends Controller
{
    public function index(Request $request): View
    {
        $filters = MonitoringDonationQuery::validatedFilters($request);

        $donasi = MonitoringDonationQuery::query($filters)
            ->latest()
            ->paginate(15)
            ->withQueryString();
        return view('admin.monitoring-donasi', compact('donasi', 'filters'));
    }
}
