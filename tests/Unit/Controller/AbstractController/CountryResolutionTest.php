<?php

declare(strict_types=1);

namespace Tests\Unit\Controller\AbstractController;

use Db;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\Controller\AbstractControllerWithRealHelpers;

final class CountryResolutionTest extends TestCase
{
    private Db $db;

    protected function setUp(): void
    {
        $this->db = $this->createMock(Db::class);
    }

    private function makeController(): AbstractControllerWithRealHelpers
    {
        return new AbstractControllerWithRealHelpers($this->db);
    }

    public function testGetPrestaCountryIdFromIsoReturnsId(): void
    {
        $this->db->method('executeS')
            ->willReturn([['id_country' => '8']]);

        $result = $this->makeController()->exposeGetPrestaCountryId('DE');

        self::assertSame(8, $result);
    }

    public function testGetPrestaCountryIdFromIsoEscapesTheIsoCode(): void
    {
        $capturedSql = null;
        $this->db->method('executeS')
            ->willReturnCallback(function (mixed $sql) use (&$capturedSql): array {
                $capturedSql = (string)$sql;
                return [['id_country' => '8']];
            });

        // the PrestaShop stub's pSQL() is addslashes()
        $this->makeController()->exposeGetPrestaCountryId("D' OR '1'='1");

        self::assertNotNull($capturedSql);
        self::assertStringContainsString(\addslashes("D' OR '1'='1"), $capturedSql);
    }

    public function testGetPrestaCountryIdFromIsoReturnsNullForEmptyResult(): void
    {
        $this->db->method('executeS')
            ->willReturn([]);

        $result = $this->makeController()->exposeGetPrestaCountryId('XX');

        self::assertNull($result);
    }

    public function testGetPrestaCountryIdFromIsoReturnsNullWhenKeyMissing(): void
    {
        $this->db->method('executeS')
            ->willReturn([[]]);

        $result = $this->makeController()->exposeGetPrestaCountryId('YY');

        self::assertNull($result);
    }

    public function testGetDefaultPrestaShopCountryIdReturnsId(): void
    {
        $this->db->method('getValue')
            ->willReturn('8');

        $result = $this->makeController()->exposeGetDefaultCountryId();

        self::assertSame(8, $result);
    }

    public function testGetDefaultPrestaShopCountryIdThrowsWhenNotFound(): void
    {
        $this->db->method('getValue')
            ->willReturn(false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Default country not found');

        $this->makeController()->exposeGetDefaultCountryId();
    }

    public function testGetJtlCountryIsoFromPrestaCountryIdReturnsDE(): void
    {
        $this->db->method('executeS')
            ->willReturn([['iso_code' => 'DE']]);

        $result = $this->makeController()->exposeGetJtlCountryIso(1);

        self::assertSame('DE', $result);
    }

    public function testGetJtlCountryIsoFromPrestaCountryIdReturnsFR(): void
    {
        $this->db->method('executeS')
            ->willReturn([['iso_code' => 'FR']]);

        $result = $this->makeController()->exposeGetJtlCountryIso(2);

        self::assertSame('FR', $result);
    }

    public function testGetJtlCountryIsoFromPrestaCountryIdReturnsEmptyStringForUnknownCountry(): void
    {
        // PrestaShop does not check that the country of an address exists
        $this->db->method('executeS')
            ->willReturn([]);

        $result = $this->makeController()->exposeGetJtlCountryIso(999999);

        self::assertSame('', $result);
    }

    public function testGetJtlCountryIsoFromPrestaCountryIdThrowsWhenTheQueryFails(): void
    {
        // an empty country would be linked and not pulled again once the database works again
        $this->db->method('executeS')
            ->willReturn(false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Could not load the country with id "8" from PrestaShop');

        $this->makeController()->exposeGetJtlCountryIso(8);
    }
}
