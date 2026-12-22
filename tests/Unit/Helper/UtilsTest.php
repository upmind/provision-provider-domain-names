<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\DomainNames\Tests\Unit\Helper;

use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Upmind\ProvisionProviders\DomainNames\Helper\Utils;
use Upmind\ProvisionProviders\DomainNames\Tests\TestCase;

class UtilsTest extends TestCase
{
    /**
     * @dataProvider formatDateProvider
     */
    #[DataProvider('formatDateProvider')]
    public function test_format_date(?string $date, ?string $format, ?string $adjustHours, ?string $expected): void
    {
        $this->assertSame($expected, Utils::formatDate($date, $format, $adjustHours));
    }

    /**
     * @return array<string,array{0:string|null,1:string|null,2:string|null,3:string|null}>
     */
    public static function formatDateProvider(): array
    {
        return [
            'null date' => [null, null, null, null],
            'empty date' => ['', null, null, null],
            'empty date with offset' => ['', null, '5', null],
            'date only' => ['2026-12-16', null, null, '2026-12-16 00:00:00'],
            'slash separated date (Internet.bs/Moniker)' => ['2026/12/16', null, null, '2026-12-16 00:00:00'],
            'date and time' => ['2026-12-16 10:30:00', null, null, '2026-12-16 10:30:00'],
            'positive offset is applied once' => ['2026-12-16 10:00:00', null, '5', '2026-12-16 15:00:00'],
            'negative offset is applied once' => ['2026-12-16 10:00:00', null, '-3', '2026-12-16 07:00:00'],
            'offset crossing midnight' => ['2026-12-16 22:00:00', null, '5', '2026-12-17 03:00:00'],
            'zero offset' => ['2026-12-16 10:00:00', null, '0', '2026-12-16 10:00:00'],
            'positive fractional offset' => ['2026-12-16 10:00:00', null, '5.5', '2026-12-16 15:30:00'],
            'negative fractional offset' => ['2026-12-16 10:00:00', null, '-3.5', '2026-12-16 06:30:00'],
            'quarter hour offset' => ['2026-12-16 10:00:00', null, '-0.75', '2026-12-16 09:15:00'],
            'signed offset with decimals' => ['2026-12-16 10:00:00', null, '+08.00', '2026-12-16 18:00:00'],
            'non-numeric offset is ignored' => ['2026-12-16 10:00:00', null, 'abc', '2026-12-16 10:00:00'],
            'empty offset is ignored' => ['2026-12-16 10:00:00', null, '', '2026-12-16 10:00:00'],
            'custom format' => ['2026-12-16 10:00:00', 'Y-m-d', null, '2026-12-16'],
            'custom format with offset' => ['2026-12-16 10:00:00', 'Y-m-d H:i', '-3', '2026-12-16 07:00'],
        ];
    }

    public function test_parse_date_returns_null_for_empty_date(): void
    {
        $this->assertNull(Utils::parseDate(null));
        $this->assertNull(Utils::parseDate(''));
        $this->assertNull(Utils::parseDate('', '5'));
    }

    public function test_parse_date_returns_carbon_instance(): void
    {
        $date = Utils::parseDate('2026/12/16');

        $this->assertInstanceOf(Carbon::class, $date);
        $this->assertSame('2026-12-16 00:00:00', $date->toDateTimeString());
    }

    public function test_parse_date_applies_offset(): void
    {
        $this->assertSame('2026-12-16 15:00:00', Utils::parseDate('2026-12-16 10:00:00', '5')->toDateTimeString());
        $this->assertSame('2026-12-16 07:00:00', Utils::parseDate('2026-12-16 10:00:00', '-3')->toDateTimeString());
    }

    public function test_format_date_matches_parse_date(): void
    {
        $this->assertSame(
            Utils::parseDate('2026-12-16 10:00:00', '5')->toDateTimeString(),
            Utils::formatDate('2026-12-16 10:00:00', null, '5')
        );
    }

    public function test_parse_date_supports_past_and_future_checks(): void
    {
        $this->assertTrue(Utils::parseDate(Carbon::now()->subDay()->toDateTimeString())->isPast());
        $this->assertFalse(Utils::parseDate(Carbon::now()->addYear()->toDateTimeString())->isPast());
    }
}
