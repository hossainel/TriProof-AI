<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;

class DownloadController extends Controller
{
    public function index(): View
    {
        $config = (array) config('triproof.downloads', []);

        $links = [
            'customer_universal' => $this->resolve((string) ($config['customer_universal'] ?? '/downloads/app-customer-release.apk')),
            'customer_arm64' => $this->resolve((string) ($config['customer_arm64'] ?? '/downloads/app-customer-arm64-v8a-release.apk')),
            'customer_armeabi' => $this->resolve((string) ($config['customer_armeabi'] ?? '/downloads/app-customer-armeabi-v7a-release.apk')),
            'factory_universal' => $this->resolve((string) ($config['factory_universal'] ?? '/downloads/app-factory-release.apk')),
            'desktop' => $this->resolve((string) ($config['desktop'] ?? '/downloads/triproof-nfc-studio.zip')),
        ];

        return view('downloads.index', [
            'links' => $links,
            'version' => (string) ($config['version'] ?? '2.2.0'),
            'desktopVersion' => (string) ($config['desktop_version'] ?? '1.0.0'),
            'releaseNotesUrl' => (string) ($config['release_notes'] ?? ''),
        ]);
    }

    private function resolve(string $value): string
    {
        $value = trim($value);

        if ($value === '') {
            return '#';
        }

        if (str_starts_with($value, 'http://') || str_starts_with($value, 'https://')) {
            return $value;
        }

        if (str_starts_with($value, '/')) {
            return url($value);
        }

        return url('/downloads/'.$value);
    }
}
