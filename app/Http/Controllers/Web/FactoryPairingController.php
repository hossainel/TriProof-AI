<?php

namespace App\Http\Controllers\Web;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Services\FactoryPairingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class FactoryPairingController extends Controller
{
    public function store(Request $request, FactoryPairingService $service): RedirectResponse
    {
        $data = $request->validate([
            'outer_serial' => ['required', 'string', 'max:512'],
            'inner_serial' => ['required', 'string', 'max:1024'],
            'station_id' => ['nullable', 'string', 'max:32', 'regex:/^[A-Za-z0-9._:-]*$/'],
        ]);

        try {
            $result = $service->pair(
                $request->user(),
                (string) $data['outer_serial'],
                (string) $data['inner_serial'],
                isset($data['station_id']) ? (string) $data['station_id'] : null,
            );
        } catch (BusinessRuleException $e) {
            return back()
                ->withInput()
                ->with('error', $e->getMessage());
        }

        return back()
            ->withInput([])
            ->with('success', 'PAIRING VERIFIED — MATCHED · '.$result['outer_serial'])
            ->with('pairing_result', $result);
    }
}
