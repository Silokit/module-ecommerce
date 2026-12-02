<?php

declare(strict_types=1);

namespace SiloKit\Ecommerce\Tests\Conformance;

use Opis\JsonSchema\Validator;

final class ManifestConformanceTest extends ContractsTestCase
{
    public function testTheModuleManifestIsValidAndMandatoryWhenMoneyIsEnabled(): void
    {
        $manifest = json_decode((string) file_get_contents(\dirname(__DIR__, 2) . '/silokit-module.json'));
        $v = new Validator();
        $v->resolver()->registerPrefix('https://silokit.local/contracts/', self::dir() . '/');
        self::assertTrue($v->validate($manifest, 'https://silokit.local/contracts/schemas/module/manifest.schema.json')->isValid());
        self::assertSame('mandatory_when_money_enabled', $manifest->class, 'Core refuses money without financial enforcement (spec 5.4)');
        self::assertSame('via_core_repositories', $manifest->permissions->database);
        self::assertSame([], $manifest->permissions->network_hosts, 'no provider calls yet; adapters will declare their hosts');
    }

    public function testEveryPublishedEventIsInTheContractsCatalog(): void
    {
        $catalog = array_column(\Symfony\Component\Yaml\Yaml::parseFile(self::dir() . '/events/catalog.yaml')['events'], 'type');
        $manifest = json_decode((string) file_get_contents(\dirname(__DIR__, 2) . '/silokit-module.json'), true);
        self::assertSame([], array_diff($manifest['events']['publishes'], $catalog));
    }
}
