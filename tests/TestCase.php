<?php

namespace Tests;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\ParallelTesting;

abstract class TestCase extends BaseTestCase
{
    private static bool $diskCleanup = false;

    /**
     * Storage::fake() diskdagi umumiy papkani ishlatadi: bir vaqtda ikkita phpunit ishlasa, biri ikkinchisining
     * fayllarini oʻchiradi yoki ustiga yozadi (testlar tasodifan yiqiladi). Shuning uchun har jarayonga alohida papka.
     */
    protected function setUp(): void
    {
        parent::setUp();
        set_time_limit(0); // sahifalardagi 115 soniya chegarasi butun test jarayoniga oʻtib qolmasin
        $token = $_SERVER['TEST_TOKEN'] ?? 'pid'.getmypid();
        ParallelTesting::resolveTokenUsing(fn () => $token);
        if (! self::$diskCleanup) {
            self::$diskCleanup = true;
            $pattern = storage_path('framework/testing/disks').'/*_test_'.$token;
            register_shutdown_function(function () use ($pattern) {
                foreach (glob($pattern, GLOB_ONLYDIR) ?: [] as $dir) {
                    (new Filesystem)->deleteDirectory($dir);
                }
            });
        }
    }
}
