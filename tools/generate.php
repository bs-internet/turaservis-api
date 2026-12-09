<?php

declare(strict_types=1);

/*
 * openapi.json üretici. Bütün eklentilerin kurulu olduğu bir Tura Servis
 * geliştirme kurulumunda çalıştırılır; rotaları ve MCP araçlarını (açıklama,
 * parametreler) okuyup OpenAPI 3.1 belgesini yazar.
 *
 *     php tools/generate.php ../turaservis > openapi.json
 *
 * Uç nokta açıklamaları ve parametreler MCP araçlarından gelir (tek kaynak);
 * girizgâh metni tools/intro.md dosyasındadır.
 */

use App\Mcp\ApiTool;
use App\Mcp\ToolCatalog;
use App\Mcp\ToolParam;
use App\Support\Turaservis;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;

$core = realpath($argv[1] ?? '../turaservis') ?: exit("Çekirdek klasörü bulunamadı.\n");
require $core.'/vendor/autoload.php';
$app = require $core.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

/** Bölümler: rota adının başı → [etiket, açıklama]. Sıra belgedeki sıradır. */
$tags = [
    'me' => ['Hesap', 'Anahtarın sahibi, pano, genel arama.'],
    'service' => ['Servis kayıtları', 'Kabul, durum akışı, kalemler, arıza tespiti, tahsilat, teslim, fiş, notlar, fotoğraflar.'],
    'members' => ['Müşteriler', 'Bireysel ve kurumsal müşteriler, yetkililer, döküm, KVKK silme.'],
    'equipment' => ['Cihazlar ve katalog', 'Cihazlar, kategoriler, markalar, aksesuarlar.'],
    'reports' => ['Raporlar', 'Özet, kasa, alacaklar; kurulu eklentilerin raporları.'],
    'settings.service' => ['Servis Tanımları', 'Servis ayarları, fiyat listesi, tanımlı arızalar ve hasarlar, teslim öncesi kontrol, özel alanlar, servis durumları.'],
    'settings.general' => ['Genel Ayarlar', 'İşletme bilgileri, görünüm, bildirimler, entegrasyonlar.'],
    'definitions' => ['Tanımlamalar', 'Ülke, il, ilçe, para birimi, dil, vergi.'],
    'tools' => ['Sistem Araçları', 'Etkinlik kayıtları, önbellek.'],
    'profile' => ['Profil', 'Anahtarın sahibinin bildirimleri ve tercihleri.'],
    'ekip' => ['Ekip', 'Eklenti: kullanıcılar, görevler, yetkiler, teknisyen ataması, hakediş.'],
    'depo' => ['Depo', 'Eklenti: parçalar, depolar, stok hareketleri, alış, sayım, parça talepleri.'],
    'teklif' => ['Teklif ve Garanti', 'Eklenti: fiyat teklifi ve müşteri onayı, garanti beyanı ve kararı.'],
    'urun' => ['Ürün Takibi', 'Eklenti: ürün kataloğu, satışlar, cihaz durumu ve değişimi, yedek cihaz.'],
    'yerinde' => ['Yerinde Servis ve Bakım', 'Eklenti: yerinde kayıt, ziyaretler, takvim, rota, bakım sözleşmeleri ve bakım işleri.'],
    'other' => ['Diğer', 'Diğer uç noktalar.'],
];

/** Eklentinin ad alanı → bölüm. */
$moduleTags = ['Ekip' => 'ekip', 'Depo' => 'depo', 'TeklifGaranti' => 'teklif', 'Urun' => 'urun', 'Yerinde' => 'yerinde'];

$tagFor = function (string $name, Route $route) use ($moduleTags): string {
    $action = (string) ($route->getActionName());

    if (preg_match('/Bsinternet\\\\Turaservis\\\\(\w+)\\\\/', $action, $m) === 1) {
        return $moduleTags[$m[1]] ?? 'other';
    }

    $short = substr($name, strlen('api.'));

    return match (true) {
        in_array($short, ['me', 'dashboard', 'search'], true) => 'me',
        str_starts_with($short, 'service.') || $short === 'service' => 'service',
        str_starts_with($short, 'members') => 'members',
        str_starts_with($short, 'equipment') => 'equipment',
        str_starts_with($short, 'reports') => 'reports',
        str_starts_with($short, 'settings.service') => 'settings.service',
        str_starts_with($short, 'settings') => 'settings.general',
        str_starts_with($short, 'definitions') || str_starts_with($short, 'tools.definitions') => 'definitions',
        str_starts_with($short, 'tools') => 'tools',
        str_starts_with($short, 'profile') => 'profile',
        default => 'other',
    };
};

$tools = [];
foreach (app(ToolCatalog::class)->tools() as $tool) {
    if ($tool instanceof ApiTool) {
        $tools[$tool->route] = $tool;
    }
}

$paramsOf = function (ApiTool $tool): array {
    $property = new ReflectionProperty(ApiTool::class, 'params');

    return $property->getValue($tool);
};

$schemaOf = function (ToolParam $param): array {
    $schema = match ($param->type) {
        'integer' => ['type' => 'integer'],
        'number' => ['type' => 'number'],
        'boolean' => ['type' => 'boolean'],
        'array' => ['type' => 'array', 'items' => $param->items === 'object' ? ['type' => 'object'] : ['type' => 'string']],
        'object' => ['type' => 'object'],
        default => ['type' => 'string'],
    };

    if ($param->enum !== null) {
        $schema['enum'] = array_values($param->enum);
    }

    return ['description' => $param->description, ...$schema];
};

$pathDescriptions = (new ReflectionClassConstant(ApiTool::class, 'PATH_PARAMS'))->getValue();

$paths = [];
$usedTags = [];

/** @var Route $route */
foreach (Router::getRoutes()->getRoutes() as $route) {
    $name = $route->getName();

    if (! is_string($name) || ! str_starts_with($name, 'api.') || ! str_starts_with($route->uri(), 'api/v1')) {
        continue;
    }

    $method = strtolower($route->methods()[0]);
    $path = '/'.ltrim(substr($route->uri(), strlen('api/v1')), '/');
    $path = $path === '/' ? '/' : rtrim($path, '/');
    $tool = $tools[$name] ?? null;
    $params = $tool === null ? [] : $paramsOf($tool);
    $tag = $tagFor($name, $route);
    $usedTags[$tag] = true;

    $operation = [
        'tags' => [$tags[$tag][0]],
        'operationId' => $tool?->name() ?? str_replace(['api.', '.', '-'], ['', '_', '_'], $name),
        'summary' => $tool?->title() ?? $name,
        'description' => trim(($tool?->description() ?? 'Dosya uç noktası; MCP aracı yoktur.')."\n\n".'Rota: `'.$name.'` · '.
            (in_array($name, ['api.me', 'api.dashboard', 'api.search'], true) || str_starts_with($name, 'api.profile.')
                ? 'izin gerekmez'
                : 'izin: `panel.'.substr($name, 4).'`').
            ($tool !== null ? ' · MCP aracı: `'.$tool->name().'`' : '')),
        'parameters' => [],
        'responses' => [
            in_array($method, ['post'], true) ? '201' : '200' => ['$ref' => '#/components/responses/Ok'],
            '401' => ['$ref' => '#/components/responses/Unauthorized'],
            '403' => ['$ref' => '#/components/responses/Forbidden'],
            '404' => ['$ref' => '#/components/responses/NotFound'],
            '422' => ['$ref' => '#/components/responses/Invalid'],
        ],
    ];

    foreach ($route->parameterNames() as $parameter) {
        $operation['parameters'][] = [
            'name' => $parameter,
            'in' => 'path',
            'required' => true,
            'description' => isset($params[$parameter]) ? $params[$parameter]->description : ($pathDescriptions[$parameter] ?? $parameter),
            'schema' => ['type' => 'string'],
        ];
    }

    $fields = array_diff_key($params, array_flip($route->parameterNames()));

    if (in_array($method, ['get', 'delete'], true)) {
        foreach ($fields as $key => $param) {
            $schema = $schemaOf($param);
            $description = $schema['description'];
            unset($schema['description']);
            $operation['parameters'][] = ['name' => $key, 'in' => 'query', 'required' => $param->required, 'description' => $description, 'schema' => $schema];
        }
    } elseif ($fields !== []) {
        $required = array_keys(array_filter($fields, fn (ToolParam $param): bool => $param->required));
        $operation['requestBody'] = [
            'required' => $required !== [],
            'content' => ['application/json' => ['schema' => array_filter([
                'type' => 'object',
                'required' => $required === [] ? null : $required,
                'properties' => array_map($schemaOf, $fields),
            ], fn ($value) => $value !== null)]],
        ];
    }

    if ($operation['parameters'] === []) {
        unset($operation['parameters']);
    }

    $paths[$path][$method] = $operation;
}

ksort($paths);

$document = [
    'openapi' => '3.1.0',
    'info' => [
        'title' => 'Tura Servis API',
        'version' => Turaservis::VERSION,
        'license' => ['name' => 'AGPL-3.0-only', 'url' => 'https://github.com/bs-internet/turaservis/blob/main/LICENSE'],
        'contact' => ['name' => 'Tura Servis', 'url' => 'https://turaservis.com'],
        'description' => file_get_contents(__DIR__.'/intro.md'),
    ],
    'servers' => [['url' => 'https://{alanadi}/api/v1', 'variables' => ['alanadi' => ['default' => 'ornek.com', 'description' => 'Tura Servis kurulumunuzun alan adı']]]],
    'security' => [['bearer' => []]],
    'tags' => array_values(array_map(fn (string $key): array => ['name' => $tags[$key][0], 'description' => $tags[$key][1]], array_values(array_filter(array_keys($tags), fn (string $key): bool => isset($usedTags[$key]))))),
    'paths' => $paths,
    'components' => [
        'securitySchemes' => ['bearer' => ['type' => 'http', 'scheme' => 'bearer', 'description' => 'Profil → API Anahtarları ekranında oluşturulan anahtar.']],
        'responses' => [
            'Ok' => ['description' => 'Başarılı. Tek kayıt `{ "data": … }`, liste `{ "data": [ … ], "meta": { … } }`, işlem `{ "message": "…", "data": … }`.', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]],
            'Unauthorized' => ['description' => 'Anahtar yok, yanlış ya da süresi dolmuş.'],
            'Forbidden' => ['description' => 'İzin yok, yalnız okuma anahtarıyla yazma denemesi ya da kullanıcı pasif.'],
            'NotFound' => ['description' => 'Kayıt yok ya da kapsamınız dışında.'],
            'Invalid' => ['description' => 'Doğrulama hatası (`errors`) ya da iş kuralı (`message`).', 'content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => ['message' => ['type' => 'string'], 'errors' => ['type' => 'object']]]]]],
        ],
    ],
];

echo json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
fwrite(STDERR, count($paths).' yol, '.array_sum(array_map('count', $paths)).' uç nokta, '.count($tools)." MCP aracı.\n");
