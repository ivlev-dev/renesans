<?php

declare(strict_types=1);

use Renesans\Translation\Catalogs\ArrayCatalog;
use Renesans\Translation\Catalogs\JsonFileCatalog;
use Renesans\Translation\ChoiceSelector;
use Renesans\Translation\LocaleNegotiator;
use Renesans\Translation\Pluralizer;
use Renesans\Translation\Translator;

ini_set('display_errors', '0');
error_reporting(E_ALL);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/vendor/autoload.php';

$quick = in_array('--quick', $argv, true);
$budget = $quick ? 0.12 : 0.4;
$warmup = 100;

$emit = static function (array $record): void {
    echo json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
};

$runBench = static function (string $name, string $notes, callable $operation) use ($budget, $warmup, $emit): void {
    try {
        for ($i = 0; $i < $warmup; $i++) {
            $operation();
        }

        $ops = 0;
        $elapsedNs = 0;
        $chunk = 32;

        while ($elapsedNs < (int) ($budget * 1_000_000_000)) {
            $start = hrtime(true);

            for ($i = 0; $i < $chunk; $i++) {
                $operation();
            }

            $elapsedNs += hrtime(true) - $start;
            $ops += $chunk;
            $chunk = min($chunk * 2, 8192);
        }

        $seconds = $elapsedNs / 1_000_000_000;
        $emit([
            'benchmark' => $name,
            'package' => 'translation',
            'ops' => $ops,
            'seconds' => $seconds,
            'ops_per_sec' => $seconds > 0.0 ? $ops / $seconds : 0.0,
            'rtt_avg_ms' => null,
            'rtt_p99_ms' => null,
            'memory_peak_bytes' => memory_get_peak_usage(true),
            'notes' => $notes,
        ]);
    } catch (Throwable $error) {
        $emit([
            'benchmark' => $name,
            'package' => 'translation',
            'skipped' => true,
            'reason' => $error::class . ': ' . $error->getMessage(),
            'notes' => $notes,
        ]);
    }
};

$catalog = new ArrayCatalog([
    'en' => [
        'greeting' => 'Hello, :name! ({name}) You have :count new messages.',
        'nested' => [
            'deep' => [
                'key' => 'Deep value for :user in :place',
            ],
        ],
        'flat.key' => 'Flat dotted value',
        'url' => 'Visit https://example.com/:path',
        'apples_explicit' => '{0} No apples|[1,4] :count apples|[5,*] :count apples',
        'apples_category' => 'one: :count apple|other: :count apples',
        'fallback_only' => 'Fallback message for :name',
    ],
    'ru' => [
        'greeting' => 'Привет, :name! ({name}) У вас :count новых сообщений.',
        'apples' => 'one: :count яблоко|few: :count яблока|many: :count яблок|other: :count яблока',
        'nested' => [
            'local' => 'Локальное значение :value',
        ],
    ],
]);

$translatorEn = new Translator($catalog, 'en', 'en');
$translatorRu = new Translator($catalog, 'ru', 'en');

$runBench('translate_plain', 'translate nested key without placeholders', static function () use ($translatorEn): void {
    $translatorEn->translate('flat.key');
});

$runBench('translate_placeholders', 'translate nested key with three placeholders', static function () use ($translatorEn): void {
    $translatorEn->translate('nested.deep.key', ['user' => 'Alice', 'place' => 'Paris']);
});

$runBench('translate_multi_placeholders', 'translate greeting with repeated and multiple placeholders', static function () use ($translatorEn): void {
    $translatorEn->translate('greeting', ['name' => 'Alice', 'count' => 3]);
});

$runBench('translate_fallback_locale', 'translate missing ru key falling back to en with placeholder', static function () use ($translatorRu): void {
    $translatorRu->translate('fallback_only', ['name' => 'Bob']);
});

$ruNumbers = [0, 1, 2, 5, 11, 21, 22, 25, 101, 111, 1.5];
$ruIndex = 0;

$runBench('translate_choice_ru', 'translateChoice ru categories with varied numbers and count placeholder', static function () use ($translatorRu, $ruNumbers, &$ruIndex): void {
    $number = $ruNumbers[$ruIndex % 11];
    $ruIndex++;
    $translatorRu->translateChoice('apples', $number, [], 'ru');
});

$enNumbers = [0, 1, 2, 5, 100];
$enIndex = 0;

$runBench('translate_choice_en_explicit', 'translateChoice en explicit intervals', static function () use ($translatorEn, $enNumbers, &$enIndex): void {
    $number = $enNumbers[$enIndex % 5];
    $enIndex++;
    $translatorEn->translateChoice('apples_explicit', $number);
});

$runBench('translate_choice_en_category', 'translateChoice en categories', static function () use ($translatorEn): void {
    $translatorEn->translateChoice('apples_category', 3);
});

$negotiator = new LocaleNegotiator();
$acceptLanguage = 'fr-CA;q=0.7, ru-RU;q=0.9, en-US;q=0.8, de;q=0.5';
$supportedLocales = ['en', 'en-US', 'ru', 'de', 'fr'];

$runBench('locale_negotiator_negotiate', 'negotiate Accept-Language header with q-values', static function () use ($negotiator, $acceptLanguage, $supportedLocales): void {
    $negotiator->negotiate($acceptLanguage, $supportedLocales, 'en');
});

$runBench('locale_negotiator_parse', 'parse Accept-Language q-values', static function () use ($negotiator, $acceptLanguage): void {
    $negotiator->parse($acceptLanguage);
});

$jsonDir = sys_get_temp_dir() . '/renesans-bench-translation-' . bin2hex(random_bytes(6));
if (!is_dir($jsonDir)) {
    mkdir($jsonDir, 0777, true);
}
$jsonMessages = [
    'home' => [
        'title' => 'Home',
        'nested' => [
            'deep' => ['key' => 'Deep JSON value for :name'],
        ],
    ],
    'flat.key' => 'Flat JSON value',
    'apples' => 'one: :count apple|other: :count apples',
];
file_put_contents($jsonDir . '/en.json', json_encode($jsonMessages, JSON_THROW_ON_ERROR));
file_put_contents($jsonDir . '/ru.json', json_encode(['home' => ['title' => 'Дом']], JSON_THROW_ON_ERROR));
register_shutdown_function(static function () use ($jsonDir): void {
    foreach (glob($jsonDir . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($jsonDir);
});

$jsonCatalog = new JsonFileCatalog($jsonDir);
$jsonCatalog->get('en', 'home.title');

$runBench('json_catalog_get_loaded', 'JsonFileCatalog cached nested lookup', static function () use ($jsonCatalog): void {
    $jsonCatalog->get('en', 'home.nested.deep.key');
});

$runBench('json_catalog_load_clear', 'JsonFileCatalog clear + file read + JSON decode + normalize', static function () use ($jsonCatalog): void {
    $jsonCatalog->clear();
    $jsonCatalog->get('en', 'home.nested.deep.key');
});

$explicitTemplate = '{0} No apples|[1,4] :count apples|[5,*] :count apples';
$categoryTemplate = 'one: :count apple|few: :count яблока|many: :count яблок|other: :count яблока';

$runBench('choice_selector_explicit', 'ChoiceSelector explicit interval rule matching', static function () use ($explicitTemplate): void {
    ChoiceSelector::select($explicitTemplate, 3, 'en');
});

$runBench('choice_selector_categories_ru', 'ChoiceSelector Russian plural category matching', static function () use ($categoryTemplate): void {
    ChoiceSelector::select($categoryTemplate, 22, 'ru');
});

$runBench('pluralizer_category', 'Pluralizer::category for ru and varied numbers', static function () use ($ruNumbers, &$ruIndex): void {
    $number = $ruNumbers[$ruIndex % 11];
    $ruIndex++;
    Pluralizer::category('ru', $number);
});
