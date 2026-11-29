<?php

declare(strict_types=1);

namespace Splitline\Core\Support;

/**
 * Canonical Garmin FIT SDK hardware catalog for manufacturers and well-known product IDs.
 */
final class FitHardwareCatalog
{
    public const int MANUFACTURER_GARMIN = 1;

    /**
     * Canonical FIT SDK manufacturer IDs covering common endurance head units, watches, and sensors.
     *
     * @var array<int, string>
     */
    public const array MANUFACTURER_NAMES = [
        1 => 'Garmin',
        6 => 'SRM',
        7 => 'Quarq',
        9 => 'Saris',
        15 => 'Dynastream',
        23 => 'Suunto',
        32 => 'Wahoo',
        38 => 'o-synce',
        40 => 'Concept2',
        41 => 'Shimano',
        48 => 'Pioneer',
        51 => '4iiii',
        60 => 'Rotor',
        63 => 'Specialized',
        68 => 'CatEye',
        69 => 'Stages',
        70 => 'Sigma Sport',
        73 => 'Wattbike',
        76 => 'Moxy',
        83 => 'Scosche',
        86 => 'Elite',
        89 => 'Tacx',
        95 => 'Stryd',
        99 => 'Look',
        100 => 'Campagnolo',
        107 => 'Magene',
        112 => 'Wtek',
        115 => 'iGPSPORT',
        121 => 'Kinetic',
        123 => 'Polar',
        135 => 'Coospo',
        255 => 'Development',
        258 => 'Lezyne',
        260 => 'Zwift',
        263 => 'Favero',
        265 => 'Strava',
        267 => 'Bryton',
        268 => 'SRAM',
        281 => 'TrainerRoad',
        289 => 'Hammerhead',
        294 => 'Coros',
        305 => 'Whoop',
        317 => 'Race Republic',
    ];

    /**
     * Canonical Garmin FIT SDK product IDs.
     *
     * @var array<int, string>
     */
    public const array GARMIN_PRODUCT_NAMES = [
        3121 => 'Edge 530',
        3122 => 'Edge 830',
        3299 => 'HRM-Dual',
        3300 => 'HRM-Pro',
        3570 => 'Edge 1030 Plus',
        3843 => 'Edge 1040',
        3865 => 'GNSS',
        3905 => 'Fenix 7S',
        3906 => 'Fenix 7',
        3907 => 'Fenix 7X',
        3943 => 'Epix Gen 2',
        3990 => 'Forerunner 255 Music',
        3992 => 'Forerunner 255',
        4024 => 'Forerunner 955',
        4061 => 'Edge 540',
        4062 => 'Edge 840',
        4130 => 'HRM-Pro Plus',
        4257 => 'Forerunner 265',
        4258 => 'Forerunner 265S',
        4312 => 'Epix Gen 2 Pro 42mm',
        4313 => 'Epix Gen 2 Pro 47mm',
        4314 => 'Epix Gen 2 Pro 51mm',
        4315 => 'Forerunner 965',
        4374 => 'Fenix 7 Pro',
        4375 => 'Forerunner 165',
        4394 => 'Instinct 2X',
        4440 => 'Edge 1050',
        4532 => 'Fenix 8 Solar',
        4533 => 'Fenix 8 Solar 51mm',
        4534 => 'Fenix 8 43mm',
        4536 => 'Fenix 8',
    ];

    public static function manufacturerName(?int $id): ?string
    {
        if ($id === null) {
            return null;
        }

        return self::MANUFACTURER_NAMES[$id] ?? null;
    }

    public static function productName(?int $manufacturerId, ?int $productId): ?string
    {
        if ($manufacturerId !== self::MANUFACTURER_GARMIN || $productId === null) {
            return null;
        }

        return self::GARMIN_PRODUCT_NAMES[$productId] ?? null;
    }
}
