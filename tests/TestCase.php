<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    /** Lets migrations run in tests without the Mockery package. */
    public $mockConsoleOutput = false;

    /** SQLite has no GREATEST(), which SmsQuota uses on MySQL. Call after the database is ready. */
    protected function addMysqlFunctions(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::connection()->getPdo()->sqliteCreateFunction('GREATEST', fn (...$v) => max($v));
        }
    }
}
