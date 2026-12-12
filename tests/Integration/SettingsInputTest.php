<?php

declare(strict_types=1);

namespace IndianOpinion\AudioToPost\Tests\Integration;

use IndianOpinion\AudioToPost\Tests\Support\WpTestCase;
use IndianOpinion\AudioToPost\WordPress\Settings;

/**
 * A settings form submitted with arrays where words belong keeps the saved
 * values, and the multipart adapter's numbers are bounded (issue 21).
 */
final class SettingsInputTest extends WpTestCase
{
    public function testArrayValuesKeepTheSavedSetting(): void
    {
        $this->settings(['model' => 'provider/model-a', 'model_base_url' => 'https://api.example.com/v1', 'currency' => 'EUR', 'language' => 'en', 'adapter' => 'fake', 'cap_money' => '5', 'multipart' => ['model' => 'whisper-x', 'endpoint' => 'https://stt.example.com/v1/audio']]);
        $this->settings([
            'model' => ['x' => 'ARR'],
            'model_base_url' => ['ARR'],
            'currency' => ['ARR'],
            'language' => ['ARR'],
            'adapter' => ['ARR'],
            'cap_money' => ['ARR'],
            'cap_minutes' => ['ARR'],
            'multipart' => ['model' => ['ARR'], 'endpoint' => ['ARR'], 'max_seconds' => 600],
        ]);
        $saved = get_option(Settings::OPTION);
        self::assertIsArray($saved);
        self::assertSame('provider/model-a', $saved['model']);
        self::assertSame('https://api.example.com/v1', $saved['model_base_url']);
        self::assertSame('EUR', $saved['currency']);
        self::assertSame('en', $saved['language']);
        self::assertSame('fake', $saved['adapter']);
        self::assertSame('5', $saved['cap_money']);
        self::assertSame('120', $saved['cap_minutes']);
        self::assertSame('whisper-x', $saved['multipart']['model']);
        self::assertSame('https://stt.example.com/v1/audio', $saved['multipart']['endpoint']);
        self::assertSame(600, $saved['multipart']['max_seconds'], 'a well-formed sibling is still saved');
        self::assertStringNotContainsString('Array', serialize($saved));
    }

    public function testSanitizeNeverStoresArrayAsText(): void
    {
        $out = Settings::sanitize(['model' => ['a'], 'model_base_url' => ['b'], 'currency' => ['c'], 'language' => ['d'], 'cap_money' => ['e'], 'cap_tokens' => ['f'], 'adapter' => ['g'], 'multipart' => ['model' => ['h']]]);
        self::assertStringNotContainsString('Array', serialize($out));
        self::assertSame('auto', $out['language']);
        self::assertSame('200000', $out['cap_tokens']);
    }

    public function testMultipartNumbersAreBounded(): void
    {
        $this->settings(['multipart' => ['max_bytes' => '999999999999', 'max_seconds' => '999999999999', 'minimum_billable_seconds' => '999999999999', 'timeout' => '999999999999']]);
        $mp = get_option(Settings::OPTION)['multipart'];
        self::assertSame(2_000_000_000, $mp['max_bytes']);
        self::assertSame(86400, $mp['max_seconds']);
        self::assertSame(3600, $mp['minimum_billable_seconds']);
        self::assertSame(3600, $mp['timeout']);
        $this->settings(['multipart' => ['max_bytes' => '0', 'max_seconds' => '-5', 'timeout' => '1']]);
        $mp = get_option(Settings::OPTION)['multipart'];
        self::assertSame(1, $mp['max_bytes']);
        self::assertSame(1, $mp['max_seconds']);
        self::assertSame(10, $mp['timeout']);
    }
}
