<?php

namespace Tests\Unit\Studio;

use App\Services\Studio\FotelloOriginals;
use PHPUnit\Framework\TestCase;

class FotelloOriginalsTest extends TestCase
{
    public function test_only_recognized_storage_prefixes_are_removed_from_historical_names(): void
    {
        $name = 'RAW_3145 View_A.CR3';
        foreach (['TODO_', 'RAW_', 'LOCAL_TODO_', 'COPIED_TODO_', 'DRONE_', 'EXTRA_'] as $prefix) {
            foreach (['1733100000', str_replace('.', '_', uniqid('', true))] as $key) {
                $this->assertSame($name, FotelloOriginals::legacyName($prefix.$key.'_'.$name, 'Renamed.CR3'));
            }
        }
        $this->assertSame($name, FotelloOriginals::legacyName($name, $name));
        $this->assertNull(FotelloOriginals::legacyName('unrelated-key.CR3', 'Renamed.CR3'));
        $this->assertNull(FotelloOriginals::legacyName('', ''));
        $opaque = '436009a3-7b72-45cc-a1a6-e1539a998156.jpg';
        $this->assertNull(FotelloOriginals::legacyName($opaque, $opaque));
    }
}
