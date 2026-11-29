<?php

declare(strict_types=1);

use Splitline\Core\Support\FitHardwareCatalog;

it('resolves canonical FIT SDK manufacturer names including corrected SDK IDs', function (?int $id, ?string $expected): void {
    expect(FitHardwareCatalog::manufacturerName($id))->toBe($expected);
})->with([
    'garmin' => [1, 'Garmin'],
    'quarq' => [7, 'Quarq'],
    'wahoo' => [32, 'Wahoo'],
    'o-synce (38)' => [38, 'o-synce'],
    'concept2 (40)' => [40, 'Concept2'],
    'moxy (76)' => [76, 'Moxy'],
    'campagnolo (100)' => [100, 'Campagnolo'],
    'wtek (112)' => [112, 'Wtek'],
    'bryton (267)' => [267, 'Bryton'],
    'race republic (317)' => [317, 'Race Republic'],
    'unknown id' => [9999, null],
    'null id' => [null, null],
]);

it('resolves canonical Garmin FIT SDK product names and ignores non-Garmin manufacturers', function (?int $manufacturerId, ?int $productId, ?string $expected): void {
    expect(FitHardwareCatalog::productName($manufacturerId, $productId))->toBe($expected);
})->with([
    'epix gen 2 pro 51mm' => [1, 4314, 'Epix Gen 2 Pro 51mm'],
    'edge 1050' => [1, 4440, 'Edge 1050'],
    'forerunner 965' => [1, 4315, 'Forerunner 965'],
    'forerunner 265' => [1, 4257, 'Forerunner 265'],
    'forerunner 265s' => [1, 4258, 'Forerunner 265S'],
    'forerunner 165' => [1, 4375, 'Forerunner 165'],
    'hrm-dual' => [1, 3299, 'HRM-Dual'],
    'hrm-pro plus' => [1, 4130, 'HRM-Pro Plus'],
    'fenix 8' => [1, 4536, 'Fenix 8'],
    'gnss' => [1, 3865, 'GNSS'],
    'non-garmin manufacturer' => [32, 4440, null],
    'unknown garmin product' => [1, 99999, null],
    'null product' => [1, null, null],
]);
