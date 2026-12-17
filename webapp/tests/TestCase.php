<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;

abstract class TestCase extends BaseTestCase
{
    private static bool $bankReady = false;

    /** The finalised bank JSON, read straight from the files (the reference the app is checked against). */
    protected static ?array $bank = null;

    protected function setUp(): void
    {
        if (! self::$bankReady && ! is_file(__DIR__.'/../database/testing.sqlite')) {
            touch(__DIR__.'/../database/testing.sqlite');
        }
        parent::setUp();
        if (! self::$bankReady) {
            Artisan::call('migrate:fresh', ['--force' => true]);
            $code = Artisan::call('bank:import');
            $this->assertSame(0, $code, Artisan::output());
            self::$bank = json_decode(file_get_contents(config('bank.path').'/question_bank.json'), true);
            self::$bankReady = true;
        }
    }

    protected function bankQuestions(): array
    {
        return self::$bank['questions'];
    }
}
