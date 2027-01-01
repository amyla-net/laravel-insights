<?php

declare(strict_types=1);

namespace Tests\Feature;

use Amyla\Insights\Contract;
use Tests\TestCase;

final class ContractTest extends TestCase
{
    public function test_only_complete_and_balanced_v1_reports_are_permitted(): void
    {
        $this->travelTo('2026-03-01 02:00:00 UTC');
        $sample = $this->sample();
        $this->assertTrue(Contract::valid($sample));
        $this->assertTrue(Contract::valid([...$sample, 'date' => Contract::earliest()]));
        foreach ([
            ['date' => '2026-02-29'],
            ['date' => '2026-2-28'],
            ['date' => '2026-03-02'],
            ['date' => '2025-09-02'],
            ['schema_version' => '1'],
            ['site' => 'www.example.org'],
            ['revision' => 0],
            ['contacts' => -1],
            ['contacts' => 4_294_967_296],
            ['views' => 3.0],
            ['views' => false],
            ['pages' => ['home' => 2]],
            ['pages' => ['home' => 3, 'private' => 0]],
            ['browsers' => ['safari' => '3']],
            ['countries' => ['DE' => 3.0]],
            ['referrers' => ['private.example' => 3]],
            ['devices' => null],
            ['email' => null],
        ] as $invalid) {
            $this->assertFalse(Contract::valid(array_replace($sample, $invalid)), json_encode($invalid, JSON_THROW_ON_ERROR));
        }
    }
}
