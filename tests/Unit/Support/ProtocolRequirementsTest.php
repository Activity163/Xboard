<?php

namespace Tests\Unit\Support;

use App\Protocols\ClashMeta;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class ProtocolRequirementsTest extends TestCase
{
    private function isCompatible(?string $clientName, ?string $version, array $server, array $requirements): bool
    {
        $rc = new ReflectionClass(ClashMeta::class);
        $obj = $rc->newInstanceWithoutConstructor();

        $norm = $rc->getMethod('normalizeProtocolRequirements');
        $props = [
            'protocolRequirements' => $norm->invoke($obj, $requirements),
            'clientName' => $clientName,
            'clientVersion' => $version,
        ];
        foreach ($props as $name => $value) {
            $rp = $rc->getProperty($name);
            $rp->setAccessible(true);
            $rp->setValue($obj, $value);
        }

        $method = $rc->getMethod('isCompatible');
        $method->setAccessible(true);
        return $method->invoke($obj, $server);
    }

    public function test_boolean_feature_flag_enforces_min_client_version(): void
    {
        $rules = [
            'meta.vless.protocol_settings.tls_settings.ech.enabled' => [1 => '1.19.9'],
        ];

        $echOn = ['type' => 'vless', 'protocol_settings' => ['tls_settings' => ['ech' => ['enabled' => true]]]];
        $echOff = ['type' => 'vless', 'protocol_settings' => ['tls_settings' => ['ech' => ['enabled' => false]]]];

        $this->assertFalse($this->isCompatible('meta', '1.18.0', $echOn, $rules));
        $this->assertTrue($this->isCompatible('meta', '1.19.9', $echOn, $rules));
        $this->assertTrue($this->isCompatible('meta', '1.19.20', $echOn, $rules));
        // 开关关闭时不要求最低版本
        $this->assertTrue($this->isCompatible('meta', '1.18.0', $echOff, $rules));
    }
}
