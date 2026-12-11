<?php

namespace Tests\Feature;

use Tests\TestCase;

class DownloadsPageTest extends TestCase
{
    public function test_downloads_page_lists_all_three_products_in_english(): void
    {
        config()->set('triproof.downloads', [
            'version' => '2.2.0',
            'customer_universal' => '/downloads/app-customer-release.apk',
            'customer_arm64' => '/downloads/app-customer-arm64-v8a-release.apk',
            'customer_armeabi' => '/downloads/app-customer-armeabi-v7a-release.apk',
            'factory_universal' => '/downloads/app-factory-release.apk',
            'desktop' => '/downloads/triproof-nfc-studio.zip',
            'desktop_version' => '1.0.0',
            'release_notes' => 'https://example.com/releases',
        ]);

        $this->get(route('downloads'))
            ->assertOk()
            ->assertSee('TriProof Apps &amp; Desktop Tools', false)
            ->assertSee('TriProof Customer App')
            ->assertSee('TriProof Factory App')
            ->assertSee('TriProof Desktop NFC Studio')
            ->assertSee('Download the APK')
            ->assertSee('Run run.py')
            ->assertSee(url('/downloads/app-customer-release.apk'), false)
            ->assertSee(url('/downloads/app-customer-arm64-v8a-release.apk'), false)
            ->assertSee(url('/downloads/app-customer-armeabi-v7a-release.apk'), false)
            ->assertSee(url('/downloads/app-factory-release.apk'), false)
            ->assertSee(url('/downloads/triproof-nfc-studio.zip'), false)
            ->assertSee('https://example.com/releases', false)
            ->assertSee('com.triproof.customer')
            ->assertSee('com.triproof.factory');
    }

    public function test_downloads_page_renders_in_bangla_from_the_session_locale(): void
    {
        $this->withSession(['locale' => 'bn'])
            ->get(route('downloads'))
            ->assertOk()
            ->assertSee('TriProof অ্যাপ ও ডেস্কটপ টুলস')
            ->assertSee('TriProof Customer App')
            ->assertSee('TriProof Factory App')
            ->assertSee('TriProof Desktop NFC Studio')
            ->assertSee('ইউনিভার্সাল APK')
            ->assertSee('সেটআপ ধাপ');
    }

    public function test_download_urls_can_point_at_external_github_releases(): void
    {
        config()->set('triproof.downloads.customer_universal', 'https://github.com/triproof/releases/download/v2.2.0/customer.apk');
        config()->set('triproof.downloads.factory_universal', 'https://github.com/triproof/releases/download/v2.2.0/factory.apk');

        $this->get(route('downloads'))
            ->assertOk()
            ->assertSee('https://github.com/triproof/releases/download/v2.2.0/customer.apk', false)
            ->assertSee('https://github.com/triproof/releases/download/v2.2.0/factory.apk', false);
    }

    public function test_public_navigation_links_to_downloads(): void
    {
        $this->get(route('about'))
            ->assertOk()
            ->assertSee(route('downloads'), false)
            ->assertSee('Downloads');

        $this->withSession(['locale' => 'bn'])
            ->get(route('about'))
            ->assertOk()
            ->assertSee('ডাউনলোড');
    }
}
