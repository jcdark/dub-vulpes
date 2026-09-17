<?php

namespace App\Http\Controllers;

use App\Services\HardwareStatus;
use Illuminate\Http\Request;

class HardwareStatusController extends Controller
{
    /** Leitura de hardware para o polling do card do dashboard. */
    public function index(Request $request)
    {
        return response()->json(app(HardwareStatus::class)->snapshot());
    }
}
