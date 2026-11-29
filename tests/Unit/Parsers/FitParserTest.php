<?php

declare(strict_types=1);

use Splitline\Core\Data\ActivityStreamData;
use Splitline\Parsers\Exceptions\ParseException;
use Splitline\Parsers\Fit\FitParser;

/**
 * Helper to build a real binary FIT v2 (14-byte header) or v1 (12-byte header) stream.
 *
 * @param  list<string>  $messages
 */
function buildFitBinary(array $messages, int $headerSize = 14): string
{
    $payload = implode('', $messages);
    $dataSize = strlen($payload);

    $header = chr($headerSize)
        .chr(0x20) // protocol version 2.0
        .pack('v', 2140) // profile version
        .pack('V', $dataSize)
        .'.FIT';

    if ($headerSize === 14) {
        $header .= pack('v', 0); // header CRC
    }

    return $header.$payload.pack('v', 0); // trailing CRC
}

/**
 * Build a FIT definition message.
 *
 * @param  list<array{0: int, 1: int, 2: int}>  $fields  [fieldNum, size, baseType]
 * @param  list<array{0: int, 1: int, 2: int}>  $devFields  [fieldNum, size, devIndex]
 */
function fitDefinition(
    int $localType,
    int $globalMsg,
    array $fields,
    bool $bigEndian = false,
    array $devFields = [],
): string {
    $hasDev = $devFields !== [];
    $header = 0x40 | ($hasDev ? 0x20 : 0x00) | ($localType & 0x0F);

    $bytes = chr($header)
        .chr(0) // reserved
        .chr($bigEndian ? 1 : 0)
        .pack($bigEndian ? 'n' : 'v', $globalMsg)
        .chr(count($fields));

    foreach ($fields as [$num, $size, $baseType]) {
        $bytes .= chr($num).chr($size).chr($baseType);
    }

    if ($hasDev) {
        $bytes .= chr(count($devFields));

        foreach ($devFields as [$num, $size, $devIdx]) {
            $bytes .= chr($num).chr($size).chr($devIdx);
        }
    }

    return $bytes;
}

function fitData(int $localType, string $payload): string
{
    return chr($localType & 0x0F).$payload;
}

function fitCompressedData(int $localType, int $timeOffset, string $payload): string
{
    $header = 0x80 | (($localType & 0x03) << 5) | ($timeOffset & 0x1F);

    return chr($header).$payload;
}

function degreesToSemicircles(float $degrees): int
{
    return (int) round($degrees * (2147483648.0 / 180.0));
}

function zipFitBytes(string $fitBytes, string $filename = '123456_ACTIVITY.fit'): string
{
    $path = tempnam(sys_get_temp_dir(), 'fit_test_zip_');
    expect($path)->toBeString();

    $zip = new ZipArchive;
    expect($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE))->toBeTrue();
    $zip->addFromString('README.txt', 'ignored');
    $zip->addFromString($filename, $fitBytes);
    $zip->close();

    $bytes = file_get_contents($path);
    @unlink($path);

    expect($bytes)->toBeString();

    return $bytes;
}

it('extracts the first .fit file entry from raw ZIP bytes', function () {
    $fitBytes = buildFitBinary([
        fitDefinition(0, 0, [[0, 1, 0x00], [1, 2, 0x84]]),
        fitData(0, chr(4).pack('v', 1)),
    ]);

    $zipBytes = zipFitBytes($fitBytes, 'ACTIVITY.FIT');
    $extracted = (new FitParser)->extractFitFromZip($zipBytes);

    expect($extracted)->toBe($fitBytes);
});

it('parses a zipped FIT file with records, laps, enhanced fields, invalid sentinels, and developer fields', function () {
    $baseFitTs = 1100000000;
    $messages = [];

    // file_id (global 0)
    $messages[] = fitDefinition(0, 0, [
        [0, 1, 0x00], // type (enum)
        [1, 2, 0x84], // manufacturer (uint16)
    ]);
    $messages[] = fitData(0, chr(4).pack('v', 1));

    // session (global 18) in big-endian to verify endianness support
    $messages[] = fitDefinition(1, 18, [
        [5, 1, 0x00], // sport
        [9, 4, 0x86], // total_distance
    ], bigEndian: true);
    $messages[] = fitData(1, chr(1).pack('N', 100000));

    // lap (global 19) with enhanced_avg_speed
    $messages[] = fitDefinition(2, 19, [
        [2, 4, 0x86],   // start_time
        [7, 4, 0x86],   // total_elapsed_time (/1000)
        [8, 4, 0x86],   // total_timer_time (/1000)
        [9, 4, 0x86],   // total_distance (/100)
        [13, 2, 0x84],  // avg_speed (/1000)
        [15, 1, 0x02],  // avg_hr
        [16, 1, 0x02],  // max_hr
        [17, 1, 0x02],  // avg_cadence
        [19, 2, 0x84],  // avg_power
        [21, 2, 0x84],  // total_ascent
        [22, 2, 0x84],  // total_descent
        [110, 4, 0x86], // enhanced_avg_speed (/1000)
    ]);
    $messages[] = fitData(2,
        pack('V', $baseFitTs)
        .pack('V', 260000) // 260.0s elapsed
        .pack('V', 250000) // 250.0s timer
        .pack('V', 100000) // 1000.0m
        .pack('v', 3900)   // legacy 3.9 m/s (overridden by enhanced)
        .chr(158)          // avg_hr
        .chr(172)          // max_hr
        .chr(176)          // avg_cadence
        .pack('v', 310)    // avg_power
        .pack('v', 24)     // ascent
        .pack('v', 18)     // descent
        .pack('V', 4000),  // enhanced 4.0 m/s
    );

    // record (global 20) WITH 2 Connect IQ developer fields (6 bytes total) to verify zero offset desync
    $messages[] = fitDefinition(
        localType: 3,
        globalMsg: 20,
        fields: [
            [253, 4, 0x86], // timestamp
            [0, 4, 0x85],   // position_lat (sint32)
            [1, 4, 0x85],   // position_long (sint32)
            [2, 2, 0x84],   // altitude (legacy)
            [3, 1, 0x02],   // heart_rate
            [4, 1, 0x02],   // cadence
            [5, 4, 0x86],   // distance
            [6, 2, 0x84],   // speed (legacy)
            [7, 2, 0x84],   // power
            [73, 4, 0x86],  // enhanced_speed
            [78, 4, 0x86],  // enhanced_altitude
        ],
        devFields: [
            [0, 2, 0], // custom 2-byte IQ field
            [1, 4, 0], // custom 4-byte IQ field
        ],
    );

    // Record 0: enhanced altitude (100m -> (100+500)*5 = 3000) & enhanced speed (4.25 m/s -> 4250)
    $messages[] = fitData(3,
        pack('V', $baseFitTs)
        .pack('V', degreesToSemicircles(-36.8485))
        .pack('V', degreesToSemicircles(174.7633))
        .pack('v', 2800)   // legacy altitude 60m (should be overridden by enhanced)
        .chr(145)
        .chr(170)
        .pack('V', 0)
        .pack('v', 3800)   // legacy speed 3.8 m/s (should be overridden by enhanced)
        .pack('v', 295)
        .pack('V', 4250)   // enhanced speed 4.25 m/s
        .pack('V', 3000)   // enhanced altitude 100.0m
        .pack('v', 999)    // dev field 0
        .pack('V', 123456), // dev field 1
    );

    // Record 1: invalid sentinels for enhanced fields, HR, and power -> falls back to legacy altitude/speed & nulls
    $messages[] = fitData(3,
        pack('V', $baseFitTs + 10)
        .pack('V', degreesToSemicircles(-36.8481))
        .pack('V', degreesToSemicircles(174.7635))
        .pack('v', 3050)       // legacy altitude 110.0m
        .chr(0xFF)             // invalid HR sentinel
        .chr(174)
        .pack('V', 4250)       // 42.5m
        .pack('v', 4100)       // legacy speed 4.1 m/s
        .pack('v', 0xFFFF)     // invalid power sentinel
        .pack('V', 0xFFFFFFFF) // invalid enhanced speed sentinel
        .pack('V', 0xFFFFFFFF) // invalid enhanced altitude sentinel
        .pack('v', 888)
        .pack('V', 654321),
    );

    $zipBytes = zipFitBytes(buildFitBinary($messages));
    $parsed = (new FitParser)->parseZip($zipBytes);

    expect($parsed)->toBeInstanceOf(ActivityStreamData::class)
        ->and($parsed->records)->toHaveCount(2);

    expect($parsed->records[0])->toMatchArray([
        'time' => 0.0,
        'distance' => 0.0,
        'altitude' => 100.0,
        'speed' => 4.25,
        'hr' => 145,
        'cadence' => 170,
        'power' => 295,
    ]);
    expect($parsed->records[0]['lat'])->toBeGreaterThan(-36.8486)->toBeLessThan(-36.8484);
    expect($parsed->records[0]['lng'])->toBeGreaterThan(174.7632)->toBeLessThan(174.7634);

    expect($parsed->records[1])->toMatchArray([
        'time' => 10.0,
        'distance' => 42.5,
        'altitude' => 110.0,
        'speed' => 4.1,
        'hr' => null,
        'cadence' => 174,
        'power' => null,
    ]);

    expect($parsed->laps)->toHaveCount(1)
        ->and($parsed->laps[0])->toBe([
            'lap' => 1,
            'distance_meters' => 1000.0,
            'duration_seconds' => 250.0,
            'elapsed_seconds' => 260.0,
            'avg_speed' => 4.0,
            'gap_seconds_per_km' => null,
            'avg_hr' => 158,
            'max_hr' => 172,
            'avg_cadence' => 176,
            'avg_power' => 310,
            'elevation_gain' => 24.0,
            'elevation_loss' => 18.0,
            'start_time' => 0.0,
        ])
        ->and($parsed->sessionMetadata)->toBe([
            'sport_id' => 1,
            'total_distance' => 1000.0,
            'manufacturer_id' => 1,
        ]);
});

it('decodes compressed timestamp header records including 5-bit rollover', function () {
    // Choose a base timestamp whose lower 5 bits are 30 (0x1E) to test rollover past 31
    $baseFitTs = (1100000000 & ~0x1F) + 30;
    $messages = [];

    // Normal record with explicit timestamp (local type 0)
    $messages[] = fitDefinition(0, 20, [
        [253, 4, 0x86],
        [5, 4, 0x86],
    ]);
    // Compressed record without explicit timestamp field (local type 1)
    $messages[] = fitDefinition(1, 20, [
        [5, 4, 0x86],
    ]);

    $messages[] = fitData(0, pack('V', $baseFitTs).pack('V', 0));
    // offset = 31 (>= 30) => +1s
    $messages[] = fitCompressedData(1, 31, pack('V', 400));
    // offset = 2 (< 31 => rollover +32) => +3s from previous (+4s total)
    $messages[] = fitCompressedData(1, 2, pack('V', 1600));
    // offset = 12 (>= 2) => +10s from previous (+14s total)
    $messages[] = fitCompressedData(1, 12, pack('V', 5600));

    $parsed = (new FitParser)->parseBinary(buildFitBinary($messages, headerSize: 12));

    expect(array_column($parsed->records, 'time'))->toBe([0.0, 1.0, 4.0, 14.0])
        ->and(array_column($parsed->records, 'distance'))->toBe([0.0, 4.0, 16.0, 56.0]);
});

it('computes cumulative Haversine distance when FIT records omit distance', function () {
    $baseFitTs = 1100000000;
    $messages = [];

    $messages[] = fitDefinition(0, 20, [
        [253, 4, 0x86],
        [0, 4, 0x85],
        [1, 4, 0x85],
    ]);

    // Move north along meridian by 0.001 degrees (~111.2m per step)
    for ($i = 0; $i < 4; $i++) {
        $messages[] = fitData(0,
            pack('V', $baseFitTs + ($i * 30))
            .pack('V', degreesToSemicircles(-36.8500 + ($i * 0.001)))
            .pack('V', degreesToSemicircles(174.7600)),
        );
    }

    $parsed = (new FitParser)->parseBinary(buildFitBinary($messages));

    expect($parsed->records[0]['distance'])->toBe(0.0)
        ->and($parsed->records[1]['distance'])->toBeGreaterThan(105.0)->toBeLessThan(118.0)
        ->and($parsed->records[3]['distance'])->toBeGreaterThan(325.0)->toBeLessThan(345.0);
});

it('downsamples series to <= 600 points, simplifies polyline to <= 400 points, and computes 1 km splits with Minetti GAP', function () {
    $baseFitTs = 1100000000;
    $messages = [];

    $messages[] = fitDefinition(0, 20, [
        [253, 4, 0x86], // timestamp
        [0, 4, 0x85],   // lat
        [1, 4, 0x85],   // lng
        [3, 1, 0x02],   // hr
        [4, 1, 0x02],   // cadence
        [5, 4, 0x86],   // distance
        [7, 2, 0x84],   // power
        [73, 4, 0x86],  // enhanced_speed
        [78, 4, 0x86],  // enhanced_altitude
    ]);

    // 750 seconds @ 4.0 m/s = 3,000 meters:
    // km 1 (0..1000m): flat (altitude 100m)
    // km 2 (1000..2000m): +6% uphill (+60m over 1000m -> 100m..160m)
    // km 3 (2000..3000m): -6% downhill (-60m over 1000m -> 160m..100m)
    for ($sec = 0; $sec <= 750; $sec++) {
        $distance = $sec * 4.0;

        if ($distance <= 1000.0) {
            $altitude = 100.0;
        } elseif ($distance <= 2000.0) {
            $altitude = 100.0 + (($distance - 1000.0) * 0.06);
        } else {
            $altitude = 160.0 - (($distance - 2000.0) * 0.06);
        }

        // Introduce gentle zigzag so polyline has > 400 raw GNSS points
        $lat = -36.8500 + ($sec * 0.00004);
        $lng = 174.7600 + (sin($sec / 5.0) * 0.0005);

        $messages[] = fitData(0,
            pack('V', $baseFitTs + $sec)
            .pack('V', degreesToSemicircles($lat))
            .pack('V', degreesToSemicircles($lng))
            .chr(155)
            .chr(178)
            .pack('V', (int) round($distance * 100))
            .pack('v', 300)
            .pack('V', 4000)
            .pack('V', (int) round(($altitude + 500.0) * 5.0)),
        );
    }

    $parsed = (new FitParser)->parseBinary(buildFitBinary($messages));

    expect($parsed->records)->toHaveCount(751)
        ->and(count($parsed->series))->toBeLessThanOrEqual(600)
        ->and($parsed->series[0]['time'])->toBe(0.0)
        ->and($parsed->series[count($parsed->series) - 1]['time'])->toBe(750.0)
        ->and(count($parsed->polyline))->toBeGreaterThan(2)->toBeLessThanOrEqual(400);

    // Check smoothed grade in uphill section (~6%)
    $uphillPoint = array_find(
        $parsed->series,
        static fn (array $pt): bool => ($pt['distance'] ?? 0.0) >= 1400.0 && ($pt['distance'] ?? 0.0) <= 1600.0,
    );
    expect($uphillPoint)->not->toBeNull()
        ->and($uphillPoint['grade'])->toBeGreaterThan(5.0)->toBeLessThan(7.0);

    expect($parsed->kmSplits)->toHaveCount(3);

    [$km1, $km2, $km3] = $parsed->kmSplits;

    // km 1: flat -> GAP equals actual pace (250 s/km)
    expect($km1['km'])->toBe(1)
        ->and($km1['distance_meters'])->toBe(1000.0)
        ->and($km1['duration_seconds'])->toBe(250.0)
        ->and($km1['pace_seconds_per_km'])->toBe(250.0)
        ->and($km1['gap_seconds_per_km'])->toBe(250.0)
        ->and($km1['avg_grade'])->toBe(0.0)
        ->and($km1['avg_hr'])->toBe(155)
        ->and($km1['avg_cadence'])->toBe(178)
        ->and($km1['avg_power'])->toBe(300);

    // km 2: +6% uphill -> GAP is faster (lower s/km) than 250 s/km
    expect($km2['km'])->toBe(2)
        ->and($km2['elevation_gain'])->toBe(60.0)
        ->and($km2['elevation_loss'])->toBe(0.0)
        ->and($km2['avg_grade'])->toBe(6.0)
        ->and($km2['gap_seconds_per_km'])->toBeLessThan(200.0)->toBeGreaterThan(170.0);

    // km 3: -6% downhill -> GAP is slower (higher s/km) than 250 s/km
    expect($km3['km'])->toBe(3)
        ->and($km3['elevation_gain'])->toBe(0.0)
        ->and($km3['elevation_loss'])->toBe(60.0)
        ->and($km3['avg_grade'])->toBe(-6.0)
        ->and($km3['gap_seconds_per_km'])->toBeGreaterThan(300.0)->toBeLessThan(380.0);
});

it('rejects malformed FIT headers and ZIP archives without a .fit entry', function () {
    $parser = new FitParser;

    expect(fn () => $parser->parseBinary('not-a-fit-file'))
        ->toThrow(ParseException::class);

    expect(fn () => $parser->extractFitFromZip('not-a-zip-archive'))
        ->toThrow(ParseException::class, 'Unable to open FIT ZIP archive');

    $path = tempnam(sys_get_temp_dir(), 'no_fit_zip_');
    expect($path)->toBeString();
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('notes.txt', 'hello');
    $zip->close();
    $zipBytes = (string) file_get_contents($path);
    @unlink($path);

    expect(fn () => $parser->extractFitFromZip($zipBytes))
        ->toThrow(ParseException::class, 'No .fit file found');

    expect(fn () => $parser->parseZip($zipBytes))
        ->toThrow(ParseException::class, 'No .fit file found');
});

it('extracts running dynamics, stamina, performance condition, doubled cadence, native GAP, run/walk splits, and workout metadata', function () {
    $baseFitTs = 1163947421;
    $messages = [];

    // workout (MSG 26)
    $messages[] = fitDefinition(0, 26, [
        [8, 10, 0x07],  // workout_name
        [10, 4, 0x86],  // duration ms
        [17, 8, 0x07],  // target label
    ]);
    $messages[] = fitData(0, str_pad('Long Run', 10, "\0").pack('V', 3720000).str_pad('147bpm', 8, "\0"));

    // time_in_zone (MSG 216) for session (ref_mesg = 18)
    $messages[] = fitDefinition(1, 216, [
        [0, 1, 0x00],   // reference_mesg (18 = session)
        [15, 2, 0x84],  // functional_threshold_power (394 W)
        [9, 12, 0x84],  // 6 x uint16 power zone bounds
    ]);
    $messages[] = fitData(1, chr(18).pack('v', 394).pack('v*', 255, 318, 353, 394, 455, 4000));

    // record (MSG 20) with extended running & physiology fields
    $messages[] = fitDefinition(2, 20, [
        [253, 4, 0x86], // timestamp
        [5, 4, 0x86],   // distance (/100)
        [73, 4, 0x86],  // enhanced_speed (/1000)
        [140, 4, 0x86], // grade_adjusted_speed (/1000)
        [78, 4, 0x86],  // enhanced_altitude
        [3, 1, 0x02],   // hr
        [4, 1, 0x02],   // single-foot cadence (78 -> 156 spm)
        [53, 1, 0x02],  // fractional_cadence (64/128 = 0.5 -> +1 spm)
        [7, 2, 0x84],   // power
        [13, 1, 0x01],  // temperature (sint8)
        [39, 2, 0x84],  // vertical_oscillation (/100 cm)
        [41, 2, 0x84],  // stance_time GCT (/10 ms)
        [83, 2, 0x84],  // vertical_ratio (/100 %)
        [85, 2, 0x84],  // step_length (/10000 m)
        [90, 1, 0x01],  // performance_condition (sint8: -1, +2)
        [108, 2, 0x84], // enhanced_respiration_rate (/100 brpm)
        [137, 1, 0x02], // stamina_potential
        [138, 1, 0x02], // stamina
    ]);

    // 2 records covering 1 km: t=0s (0m, perf=+2, stam=100/100) and t=360s (1000m, perf=-1, stam=80/78)
    $messages[] = fitData(2,
        pack('V', $baseFitTs)
        .pack('V', 0)
        .pack('V', 2778)
        .pack('V', 2857) // native GAP = 350.0 s/km
        .pack('V', 3000) // 100m
        .chr(150)
        .chr(78)
        .chr(64)         // (78 + 0.5) * 2 = 157 spm
        .pack('v', 340)
        .chr(16)         // 16 C
        .pack('v', 885)  // 8.85 cm
        .pack('v', 2960) // 296.0 ms
        .pack('v', 899)  // 8.99 %
        .pack('v', 9954) // 0.995 m
        .chr(2)          // +2 perf condition
        .pack('v', 3480) // 34.8 brpm
        .chr(100)        // potential 100
        .chr(100),       // stamina 100
    );

    $messages[] = fitData(2,
        pack('V', $baseFitTs + 360)
        .pack('V', 100000)
        .pack('V', 2778)
        .pack('V', 2857)
        .pack('V', 3000)
        .chr(154)
        .chr(78)
        .chr(0)          // 78 * 2 = 156 spm
        .pack('v', 345)
        .chr(14)         // 14 C -> avg 15.0 C
        .pack('v', 890)
        .pack('v', 2940)
        .pack('v', 900)
        .pack('v', 10000)
        .chr(0xFF & -1)  // -1 perf condition (sint8 = 255)
        .pack('v', 3520)
        .chr(80)
        .chr(78),
    );

    // lap (MSG 19) with single-foot cadence + native GAP speed
    $messages[] = fitDefinition(3, 19, [
        [7, 4, 0x86],
        [8, 4, 0x86],
        [9, 4, 0x86],
        [110, 4, 0x86],
        [161, 4, 0x86], // avg_grade_adjusted_speed
        [17, 1, 0x02],  // avg_cadence (78)
        [80, 1, 0x02],  // fractional_avg_cadence (64 -> +0.5 -> 157 spm)
    ]);
    $messages[] = fitData(3,
        pack('V', 360000)
        .pack('V', 360000)
        .pack('V', 100000)
        .pack('V', 2778)
        .pack('V', 2857)
        .chr(78)
        .chr(64),
    );

    // run/walk split (MSG 312)
    $messages[] = fitDefinition(4, 312, [
        [0, 1, 0x00],  // split_type (17=run, 18=walk)
        [2, 4, 0x86],  // timer ms
        [3, 4, 0x86],  // distance cm
        [9, 4, 0x86],  // start_time
        [27, 4, 0x86], // end_time
    ]);
    $messages[] = fitData(4, chr(17).pack('V', 300000).pack('V', 85000).pack('V', $baseFitTs).pack('V', $baseFitTs + 300));
    $messages[] = fitData(4, chr(18).pack('V', 60000).pack('V', 15000).pack('V', $baseFitTs + 300).pack('V', $baseFitTs + 360));

    // session (MSG 18) with sport=1 (running), stamina, feel/rpe, execution score, BB, sweat, BMR
    $messages[] = fitDefinition(5, 18, [
        [5, 1, 0x00],   // sport = 1 (running)
        [185, 1, 0x02], // execution_score = 88
        [192, 1, 0x02], // workout_feel = 50
        [193, 1, 0x02], // workout_rpe = 80
        [196, 2, 0x84], // bmr_calories = 99
        [178, 2, 0x84], // sweat_loss_ml = 1047
        [205, 1, 0x02], // begin_stamina = 100
        [206, 1, 0x02], // end_stamina = 43
        [207, 1, 0x02], // min_stamina = 41
        [211, 4, 0x86], // avg_grade_adjusted_speed = 2691
        [212, 1, 0x02], // wind_enabled = 1
        [215, 1, 0x02], // begin_body_battery = 78
        [216, 1, 0x02], // end_body_battery = 61
    ]);
    $messages[] = fitData(5,
        chr(1).chr(88).chr(50).chr(80).pack('v', 99).pack('v', 1047)
        .chr(100).chr(43).chr(41).pack('V', 2691).chr(1).chr(78).chr(61),
    );

    $parsed = (new FitParser)->parseBinary(buildFitBinary($messages));

    expect($parsed->records[0]['cadence'])->toBe(157)
        ->and($parsed->records[1]['cadence'])->toBe(156)
        ->and($parsed->records[0]['performance_condition'])->toBe(2)
        ->and($parsed->records[1]['performance_condition'])->toBe(-1)
        ->and($parsed->records[0]['stamina'])->toBe(100)
        ->and($parsed->records[1]['stamina'])->toBe(78)
        ->and($parsed->records[1]['stamina_potential'])->toBe(80)
        ->and($parsed->records[0]['gct'])->toBe(296.0)
        ->and($parsed->records[0]['vertical_ratio'])->toBe(8.99)
        ->and($parsed->records[0]['vertical_oscillation'])->toBe(8.85)
        ->and($parsed->records[0]['stride_length'])->toBe(0.995)
        ->and($parsed->records[0]['respiration'])->toBe(34.8)
        ->and($parsed->laps[0]['avg_cadence'])->toBe(157)
        ->and($parsed->laps[0]['gap_seconds_per_km'])->toBe(350.02)
        ->and($parsed->kmSplits[0]['gap_seconds_per_km'])->toBe(350.02)
        ->and($parsed->runWalkSegments)->toHaveCount(2)
        ->and($parsed->runWalkSegments[0]['type'])->toBe('run')
        ->and($parsed->runWalkSegments[1]['type'])->toBe('walk')
        ->and($parsed->sessionSummary)->toMatchArray([
            'begin_stamina' => 100,
            'end_stamina' => 43,
            'min_stamina' => 41,
            'workout_feel' => 50,
            'workout_rpe' => 80,
            'execution_score' => 88,
            'begin_body_battery' => 78,
            'end_body_battery' => 61,
            'bmr_calories' => 99,
            'sweat_loss_ml' => 1047,
            'avg_grade_adjusted_speed' => 2.691,
            'avg_temperature' => 15.0,
            'wind_enabled' => true,
            'ftp' => 394.0,
            'power_zone_bounds' => [255, 318, 353, 394, 455],
            'run_duration_seconds' => 300.0,
            'walk_duration_seconds' => 60.0,
        ])
        ->and($parsed->sessionSummary['workout_meta'])->toBe([
            'name' => 'Long Run',
            'description' => '147bpm',
        ])
        ->and($parsed->sessionSummary)->not->toHaveKey('sport_id')
        ->and($parsed->sessionMetadata)->toBe(['sport_id' => 1]);
});

it('decodes cycling L/R balance, pedaling dynamics, MTB grit/flow streams, and jump events', function () {
    $baseFitTs = 1161204100;
    $messages = [];

    // record (MSG 20) with L/R balance, TE/PS, grit, flow
    $messages[] = fitDefinition(0, 20, [
        [253, 4, 0x86],
        [4, 1, 0x02],   // biking cadence (85 rpm - must NOT be doubled)
        [30, 1, 0x02],  // left_right_balance (0x80 | 52 = 180 -> 52% right -> 48% left)
        [43, 1, 0x02],  // left_te (150 / 2 = 75.0%)
        [44, 1, 0x02],  // right_te (156 / 2 = 78.0%)
        [45, 1, 0x02],  // left_ps (44 / 2 = 22.0%)
        [46, 1, 0x02],  // right_ps (48 / 2 = 24.0%)
        [114, 4, 0x88], // grit (float32)
        [115, 4, 0x88], // flow (float32)
    ]);
    $messages[] = fitData(0,
        pack('V', $baseFitTs)
        .chr(85)
        .chr(0x80 | 52)
        .chr(150).chr(156).chr(44).chr(48)
        .pack('g', 14.5)
        .pack('g', 3.25),
    );

    // jump (MSG 285)
    $messages[] = fitDefinition(1, 285, [
        [253, 4, 0x86],
        [0, 4, 0x88], // distance m
        [3, 4, 0x88], // hang time s
        [4, 4, 0x88], // score
        [5, 4, 0x85], // lat
        [6, 4, 0x85], // lng
        [7, 2, 0x84], // speed (/1000)
    ]);
    $messages[] = fitData(1,
        pack('V', $baseFitTs + 45)
        .pack('g', 3.14)
        .pack('g', 0.38)
        .pack('g', 77.4)
        .pack('V', degreesToSemicircles(-43.59))
        .pack('V', degreesToSemicircles(172.64))
        .pack('v', 8360),
    );

    // session (MSG 18): cycling (sport = 2)
    $messages[] = fitDefinition(2, 18, [
        [5, 1, 0x00],
    ]);
    $messages[] = fitData(2, chr(2));

    $parsed = (new FitParser)->parseBinary(buildFitBinary($messages));

    expect($parsed->records[0]['cadence'])->toBe(85)
        ->and($parsed->records[0]['left_balance'])->toBe(48.0)
        ->and($parsed->records[0]['left_te'])->toBe(75.0)
        ->and($parsed->records[0]['right_te'])->toBe(78.0)
        ->and($parsed->records[0]['left_ps'])->toBe(22.0)
        ->and($parsed->records[0]['right_ps'])->toBe(24.0)
        ->and($parsed->records[0]['grit'])->toBe(14.5)
        ->and($parsed->records[0]['flow'])->toBe(3.25)
        ->and($parsed->jumps)->toHaveCount(1)
        ->and($parsed->jumps[0])->toMatchArray([
            'time' => 45.0,
            'distance_meters' => 3.14,
            'hang_time_seconds' => 0.38,
            'score' => 77.4,
            'speed' => 8.36,
        ]);
});

it('populates all standalone sessionMetadata keys for running with doubled fractional cadence and enhanced speeds', function () {
    // 2026-04-12T06:30:00Z -> unix 1775975400 -> FIT ts = 1775975400 - 631065600 = 1144909800
    $fitStartTs = 1144909800;
    $messages = [];

    // file_id (MSG 0)
    $messages[] = fitDefinition(0, 0, [
        [0, 1, 0x00], // type
        [1, 2, 0x84], // manufacturer_id (1 = Garmin)
        [2, 2, 0x84], // product_id (4257 = Forerunner 965)
    ]);
    $messages[] = fitData(0, chr(4).pack('v', 1).pack('v', 4257));

    // session (MSG 18) with every standalone metadata field
    $messages[] = fitDefinition(1, 18, [
        [2, 4, 0x86],   // start_time
        [5, 1, 0x00],   // sport_id (1 = running)
        [6, 1, 0x00],   // sub_sport_id (3 = trail)
        [7, 4, 0x86],   // total_elapsed_time (/1000)
        [8, 4, 0x86],   // total_timer_time (/1000)
        [9, 4, 0x86],   // total_distance (/100)
        [11, 2, 0x84],  // total_calories
        [14, 2, 0x84],  // legacy avg_speed (/1000, overridden by 124)
        [15, 2, 0x84],  // legacy max_speed (/1000, overridden by 125)
        [16, 1, 0x02],  // avg_hr
        [17, 1, 0x02],  // max_hr
        [18, 1, 0x02],  // avg_cadence (88 + 32/128 = 88.25 -> doubled = 176.5)
        [19, 1, 0x02],  // max_cadence (94 + 64/128 = 94.5 -> doubled = 189.0)
        [20, 2, 0x84],  // avg_power
        [21, 2, 0x84],  // max_power
        [22, 2, 0x84],  // total_ascent
        [23, 2, 0x84],  // total_descent
        [92, 1, 0x02],  // avg_fractional_cadence (32/128 = 0.25)
        [93, 1, 0x02],  // max_fractional_cadence (64/128 = 0.5)
        [124, 4, 0x86], // enhanced_avg_speed (/1000)
        [125, 4, 0x86], // enhanced_max_speed (/1000)
    ]);
    $messages[] = fitData(1,
        pack('V', $fitStartTs)
        .chr(1)
        .chr(3)
        .pack('V', 3665500)  // 3665.5s
        .pack('V', 3600250)  // 3600.25s
        .pack('V', 1425050)  // 14250.5m
        .pack('v', 892)
        .pack('v', 3500)     // legacy 3.5 m/s (overridden)
        .pack('v', 4800)     // legacy 4.8 m/s (overridden)
        .chr(156)
        .chr(178)
        .chr(88)
        .chr(94)
        .pack('v', 342)
        .pack('v', 495)
        .pack('v', 285)
        .pack('v', 279)
        .chr(32)
        .chr(64)
        .pack('V', 3958)     // enhanced 3.958 m/s
        .pack('V', 5412),    // enhanced 5.412 m/s
    );

    $parsed = (new FitParser)->parseBinary(buildFitBinary($messages));

    expect($parsed->sessionSummary)->toBe([])
        ->and($parsed->sessionMetadata)->toBe([
            'sport_id' => 1,
            'sub_sport_id' => 3,
            'start_timestamp_utc' => '2026-04-12T06:30:00Z',
            'total_elapsed_time' => 3665.5,
            'total_timer_time' => 3600.25,
            'total_distance' => 14250.5,
            'total_calories' => 892,
            'avg_hr' => 156,
            'max_hr' => 178,
            'avg_speed' => 3.958,
            'max_speed' => 5.412,
            'total_ascent' => 285.0,
            'total_descent' => 279.0,
            'avg_power' => 342.0,
            'max_power' => 495.0,
            'avg_cadence' => 176.5,
            'max_cadence' => 189.0,
            'manufacturer_id' => 1,
            'product_id' => 4257,
        ]);
});

it('keeps cycling cadence undoubled and falls back to legacy session speeds when enhanced speeds are invalid', function () {
    $messages = [];

    $messages[] = fitDefinition(0, 18, [
        [5, 1, 0x00],   // sport_id = 2 (cycling)
        [14, 2, 0x84],  // legacy avg_speed = 9.25 m/s
        [15, 2, 0x84],  // legacy max_speed = 14.8 m/s
        [18, 1, 0x02],  // avg_cadence = 86 rpm
        [19, 1, 0x02],  // max_cadence = 112 rpm
        [92, 1, 0x02],  // avg_fractional_cadence = 64/128 (0.5)
        [93, 1, 0x02],  // max_fractional_cadence = 0xFF (invalid)
        [124, 4, 0x86], // enhanced_avg_speed = 0xFFFFFFFF (invalid -> fallback to field 14)
        [125, 4, 0x86], // enhanced_max_speed = 0xFFFFFFFF (invalid -> fallback to field 15)
    ]);
    $messages[] = fitData(0,
        chr(2)
        .pack('v', 9250)
        .pack('v', 14800)
        .chr(86)
        .chr(112)
        .chr(64)
        .chr(0xFF)
        .pack('V', 0xFFFFFFFF)
        .pack('V', 0xFFFFFFFF),
    );

    $parsed = (new FitParser)->parseBinary(buildFitBinary($messages));

    expect($parsed->sessionMetadata)->toBe([
        'sport_id' => 2,
        'avg_speed' => 9.25,
        'max_speed' => 14.8,
        'avg_cadence' => 86.5,
        'max_cadence' => 112.0,
    ]);
});

it('omits missing and invalid sentinel fields from sessionMetadata', function () {
    $messages = [];

    // file_id with invalid manufacturer & product sentinels
    $messages[] = fitDefinition(0, 0, [
        [1, 2, 0x84], // manufacturer_id = 0xFFFF (invalid)
        [2, 2, 0x84], // product_id = 0xFFFF (invalid)
    ]);
    $messages[] = fitData(0, pack('v', 0xFFFF).pack('v', 0xFFFF));

    // session with all invalid sentinels
    $messages[] = fitDefinition(1, 18, [
        [2, 4, 0x86],   // start_time = 0xFFFFFFFF
        [5, 1, 0x00],   // sport_id = 0xFF
        [6, 1, 0x00],   // sub_sport_id = 0xFF
        [7, 4, 0x86],   // total_elapsed_time = 0xFFFFFFFF
        [8, 4, 0x86],   // total_timer_time = 0xFFFFFFFF
        [9, 4, 0x86],   // total_distance = 0xFFFFFFFF
        [11, 2, 0x84],  // total_calories = 0xFFFF
        [14, 2, 0x84],  // avg_speed = 0xFFFF
        [15, 2, 0x84],  // max_speed = 0xFFFF
        [16, 1, 0x02],  // avg_hr = 0xFF
        [17, 1, 0x02],  // max_hr = 0xFF
        [18, 1, 0x02],  // avg_cadence = 0xFF
        [19, 1, 0x02],  // max_cadence = 0xFF
        [20, 2, 0x84],  // avg_power = 0xFFFF
        [21, 2, 0x84],  // max_power = 0xFFFF
        [22, 2, 0x84],  // total_ascent = 0xFFFF
        [23, 2, 0x84],  // total_descent = 0xFFFF
        [92, 1, 0x02],  // avg_fractional_cadence = 0xFF
        [93, 1, 0x02],  // max_fractional_cadence = 0xFF
        [124, 4, 0x86], // enhanced_avg_speed = 0xFFFFFFFF
        [125, 4, 0x86], // enhanced_max_speed = 0xFFFFFFFF
    ]);
    $messages[] = fitData(1,
        pack('V', 0xFFFFFFFF)
        .chr(0xFF)
        .chr(0xFF)
        .pack('V', 0xFFFFFFFF)
        .pack('V', 0xFFFFFFFF)
        .pack('V', 0xFFFFFFFF)
        .pack('v', 0xFFFF)
        .pack('v', 0xFFFF)
        .pack('v', 0xFFFF)
        .chr(0xFF)
        .chr(0xFF)
        .chr(0xFF)
        .chr(0xFF)
        .pack('v', 0xFFFF)
        .pack('v', 0xFFFF)
        .pack('v', 0xFFFF)
        .pack('v', 0xFFFF)
        .chr(0xFF)
        .chr(0xFF)
        .pack('V', 0xFFFFFFFF)
        .pack('V', 0xFFFFFFFF),
    );

    $parsed = (new FitParser)->parseBinary(buildFitBinary($messages));

    expect($parsed->sessionMetadata)->toBe([]);
});

it('normalizes grit to per-second rate and bin-averages flow including zeros, power, cadence, and running dynamics across downsampled series bins', function () {
    $baseFitTs = 1164000000;
    $messages = [];

    // cycling session (sport = 2)
    $messages[] = fitDefinition(0, 18, [
        [5, 1, 0x00],
    ]);
    $messages[] = fitData(0, chr(2));

    $messages[] = fitDefinition(1, 20, [
        [253, 4, 0x86], // timestamp
        [4, 1, 0x02],   // cadence
        [7, 2, 0x84],   // power
        [73, 4, 0x86],  // enhanced_speed
        [108, 2, 0x84], // respiration
        [114, 4, 0x88], // grit (float32)
        [115, 4, 0x88], // flow (float32)
    ]);

    // 1200 records (2 records per downsampled bin):
    // Odd ticks carry grit=5.0, flow=8.0, power=300W; even ticks carry grit=0.0, flow=0.0, power=100W.
    // Over each 2-second bin: grit/s = (5.0 + 0.0)/2 = 2.5, flow (including zero) = (8.0 + 0.0)/2 = 4.0, power = 200W.
    for ($sec = 0; $sec < 1200; $sec++) {
        $isOdd = ($sec % 2) === 1;
        $grit = $isOdd ? 5.0 : 0.0;
        $flow = $isOdd ? 8.0 : 0.0;
        $power = $isOdd ? 300 : 100;
        $cadence = $isOdd ? 90 : 0;

        $messages[] = fitData(1,
            pack('V', $baseFitTs + $sec)
            .chr($cadence)
            .pack('v', $power)
            .pack('V', 6000)
            .pack('v', 3200)
            .pack('g', $grit)
            .pack('g', $flow),
        );
    }

    $parsed = (new FitParser)->parseBinary(buildFitBinary($messages));

    expect($parsed->series)->toHaveCount(600);

    // Step 1 bin covers indices [1, 2] (2s) -> grit/s = 2.5, flow = 4.0 (includes zero), power = 200W
    expect($parsed->series[1]['grit'])->toBe(2.5)
        ->and($parsed->series[1]['flow'])->toBe(4.0)
        ->and($parsed->series[1]['power'])->toBe(200)
        ->and($parsed->series[1]['cadence'])->toBe(90)
        ->and($parsed->series[1]['respiration'])->toBe(32.0);

    // Step 300 bin covers indices [600, 601, 602] (3s: 2 even + 1 odd)
    $midPoint = $parsed->series[300];
    expect($midPoint['power'])->toBe(167)
        ->and($midPoint['grit'])->toBe(1.67)
        ->and($midPoint['flow'])->toBe(2.67)
        ->and($midPoint['cadence'])->toBe(90)
        ->and($midPoint['respiration'])->toBe(32.0);
});

it('extracts rich lap fields, joins per-lap time-in-zone buckets, and parses full workout step definitions', function () {
    $baseFitTs = 1164855620;
    $messages = [];

    // session (sport=1 running)
    $messages[] = fitDefinition(0, 18, [
        [5, 1, 0x00],
    ]);
    $messages[] = fitData(0, chr(1));

    // lap (MSG 19) with all extended fields + uint16 left_balance (right flag set: 51.5% right -> 48.5% left)
    $messages[] = fitDefinition(1, 19, [
        [254, 2, 0x84], // message_index = 7 with the selected flag set
        [7, 4, 0x86],   // elapsed
        [8, 4, 0x86],   // timer
        [9, 4, 0x86],   // distance
        [11, 2, 0x84],  // calories
        [15, 1, 0x02],  // avg_hr
        [16, 1, 0x02],  // max_hr
        [17, 1, 0x02],  // avg_cadence (82 -> 165 with 64/128)
        [18, 1, 0x02],  // max_cadence (90 -> 181 with 64/128)
        [19, 2, 0x84],  // avg_power
        [20, 2, 0x84],  // max_power
        [23, 1, 0x00],  // intensity (5 = interval)
        [24, 1, 0x00],  // lap_trigger (1 = time)
        [33, 2, 0x84],  // normalized_power
        [34, 2, 0x84],  // left_balance uint16 (0x8000 | 5150 -> 48.5% left)
        [41, 4, 0x86],  // total_work
        [50, 1, 0x01],  // avg_temperature
        [71, 2, 0x84],  // wkt_step_index
        [77, 2, 0x84],  // avg_vertical_oscillation (/100)
        [79, 2, 0x84],  // avg_ground_contact_time (/10)
        [80, 1, 0x02],  // avg_fractional_cadence
        [81, 1, 0x02],  // max_fractional_cadence
        [110, 4, 0x86], // enhanced_avg_speed
        [111, 4, 0x86], // enhanced_max_speed
        [118, 2, 0x84], // avg_vertical_ratio (/100)
        [120, 2, 0x84], // avg_stride_length (/10000)
        [136, 2, 0x84], // avg_respiration_rate (/100)
        [137, 2, 0x84], // max_respiration_rate (/100)
        [149, 4, 0x88], // grit
        [151, 2, 0x84], // jump_count
        [152, 1, 0x02], // execution_score
        [154, 4, 0x88], // avg_flow
        [163, 1, 0x02], // unpaved_pct
    ]);
    $messages[] = fitData(1,
        pack('v', 0x8000 | 7)
        .pack('V', 60000)
        .pack('V', 60000)
        .pack('V', 30000)
        .pack('v', 18)
        .chr(165)
        .chr(178)
        .chr(82)
        .chr(90)
        .pack('v', 420)
        .pack('v', 510)
        .chr(5)
        .chr(1)
        .pack('v', 430)
        .pack('v', 0x8000 | 5150)
        .pack('V', 25200)
        .chr(21)
        .pack('v', 1)
        .pack('v', 1025)
        .pack('v', 2410)
        .chr(64)
        .chr(64)
        .pack('V', 5000)
        .pack('V', 5600)
        .pack('v', 715)
        .pack('v', 14800)
        .pack('v', 3650)
        .pack('v', 4210)
        .pack('g', 12.4)
        .pack('v', 3)
        .chr(96)
        .pack('g', 2.85)
        .chr(40),
    );

    // time_in_zone (MSG 216) for FIT lap index 7, the first displayed lap.
    $messages[] = fitDefinition(2, 216, [
        [0, 2, 0x84],   // reference_mesg
        [1, 2, 0x84],   // reference_index
        [2, 28, 0x86],  // 7 x uint32 time_in_hr_zone (ms): [belowZ1, Z1, Z2, Z3, Z4, Z5, aboveZ5]
        [5, 32, 0x86],  // time_in_power_zone (ms), padded after five configured zones
        [6, 6, 0x02],   // hr_zone_high_boundary
        [9, 16, 0x84],  // power_zone_high_boundary, with two invalid trailing entries
    ]);
    $messages[] = fitData(2,
        pack('v*', 19, 7)
        .pack('V*', 2000, 5000, 10006, 0, 20000, 8000, 1000)
        .pack('V*', 1000, 3000, 6000, 9000, 0xFFFFFFFF, 15000, 0, 0)
        .pack('C*', 129, 142, 154, 168, 181, 195)
        .pack('v*', 260, 324, 359, 401, 463, 4000, 0xFFFF, 0xFFFF),
    );

    // workout (MSG 26) & workout_step (MSG 27): warmup (HR target), interval (speed target), rest (open), repeat x3
    $messages[] = fitDefinition(3, 26, [
        [8, 12, 0x07],
        [10, 4, 0x86],
        [17, 10, 0x07],
    ]);
    $messages[] = fitData(3, str_pad('Track 3x400', 12, "\0").pack('V', 1800000).str_pad('3x400m', 10, "\0"));

    $messages[] = fitDefinition(4, 27, [
        [254, 2, 0x84], // step_index
        [1, 1, 0x00],   // duration_type
        [2, 4, 0x86],   // duration_value
        [3, 1, 0x00],   // target_type
        [4, 4, 0x86],   // target_value / repeat_count
        [5, 4, 0x86],   // custom_target_value_low
        [6, 4, 0x86],   // custom_target_value_high
        [7, 1, 0x00],   // intensity
    ]);
    // Step 0: warmup 600s, HR 135..150 bpm (FIT +100 offset => 235..250)
    $messages[] = fitData(4, pack('v', 0).chr(0).pack('V', 600000).chr(1).pack('V', 0).pack('V', 235).pack('V', 250).chr(2));
    // Step 1: interval 400m distance, speed 4.5..5.0 m/s
    $messages[] = fitData(4, pack('v', 1).chr(1).pack('V', 40000).chr(0).pack('V', 0).pack('V', 4500).pack('V', 5000).chr(5));
    // Step 2: rest 90s, open target
    $messages[] = fitData(4, pack('v', 2).chr(0).pack('V', 90000).chr(2).pack('V', 0).pack('V', 0).pack('V', 0).chr(1));
    // Step 3: repeat from step 1, 3 times
    $messages[] = fitData(4, pack('v', 3).chr(6).pack('V', 1).chr(0xFF).pack('V', 3).pack('V', 0xFFFFFFFF).pack('V', 0xFFFFFFFF).chr(0));

    $parsed = (new FitParser)->parseBinary(buildFitBinary($messages));

    expect($parsed->laps)->toHaveCount(1)
        ->and($parsed->laps[0])->toMatchArray([
            'lap' => 1,
            'intensity' => 'interval',
            'normalized_power' => 430,
            'max_power' => 510,
            'max_speed' => 5.6,
            'total_work' => 25200.0,
            'calories' => 18,
            'avg_cadence' => 165,
            'max_cadence' => 181,
            'avg_vertical_oscillation' => 10.25,
            'avg_vertical_ratio' => 7.15,
            'avg_ground_contact_time' => 241.0,
            'avg_stride_length' => 1.48,
            'avg_respiration_rate' => 36.5,
            'max_respiration_rate' => 42.1,
            'avg_temperature' => 21.0,
            'left_balance' => 48.5,
            'grit' => 12.4,
            'avg_flow' => 2.85,
            'jump_count' => 3,
            'unpaved_pct' => 40.0,
            'execution_score' => 96,
            'wkt_step_index' => 1,
            'hr_zones' => [5.0, 10.01, 0.0, 20.0, 8.0],
            'power_zones' => [3.0, 6.0, 9.0, null, 15.0],
        ]);

    $workoutMeta = $parsed->sessionSummary['workout_meta'] ?? null;
    expect($workoutMeta)->toBeArray()
        ->and($workoutMeta['name'])->toBe('Track 3x400')
        ->and($workoutMeta['target_hr_low'])->toBe(135)
        ->and($workoutMeta['target_hr_high'])->toBe(150)
        ->and($workoutMeta['steps'])->toHaveCount(4)
        ->and($workoutMeta['steps'][0])->toMatchArray([
            'step_index' => 0,
            'intensity' => 'warmup',
            'duration_type' => 'time',
            'duration_value' => 600.0,
            'target_type' => 'heart_rate',
            'target_low' => 135,
            'target_high' => 150,
        ])
        ->and($workoutMeta['steps'][1])->toMatchArray([
            'step_index' => 1,
            'intensity' => 'interval',
            'duration_type' => 'distance',
            'duration_value' => 400.0,
            'target_type' => 'speed',
            'target_low' => 4.5,
            'target_high' => 5.0,
        ])
        ->and($workoutMeta['steps'][3])->toMatchArray([
            'step_index' => 3,
            'duration_type' => 'repeat_until_steps_cmplt',
            'duration_value' => null,
            'repeat_from_step' => 1,
            'repeat_count' => 3,
        ]);
});

it('parses workout intervals with HR recovery, events, devices, weather, physiology, GPS metadata, and running 1Hz analytics', function () {
    $baseFitTs = 1164855620;
    $messages = [];

    // user_profile (MSG 3): weight = 75.0 kg (750)
    $messages[] = fitDefinition(0, 3, [
        [4, 2, 0x84],
    ]);
    $messages[] = fitData(0, pack('v', 750));

    // session (MSG 18): running with sweat, water, calories consumed
    $messages[] = fitDefinition(1, 18, [
        [5, 1, 0x00],
        [177, 2, 0x84], // calories_consumed
        [178, 2, 0x84], // sweat_loss_ml
        [179, 2, 0x84], // water_consumed_ml
    ]);
    $messages[] = fitData(1, chr(1).pack('v', 150).pack('v', 800).pack('v', 500));

    // physio_metrics (MSG 140): vo2max_precise = 52.5 -> (52.5/3.5)*65536 = 983040, recovery = 1440m (24.0h), epoc = 120.0 -> 120*65536 = 7864320
    $messages[] = fitDefinition(2, 140, [
        [7, 4, 0x86],  // vo2max
        [9, 2, 0x84],  // recovery_time (min)
        [37, 4, 0x86], // epoc_load
        [65, 1, 0x02], // lthr
        [66, 2, 0x84], // ftp_snapshot
    ]);
    $messages[] = fitData(2, pack('V', 983040).pack('v', 1440).pack('V', 7864320).chr(174).pack('v', 385));

    // session time_in_zone (MSG 216): hr_zone_bounds
    $messages[] = fitDefinition(3, 216, [
        [0, 1, 0x00],
        [6, 6, 0x02], // 6 x uint8 hr_zone_bounds
    ]);
    $messages[] = fitData(3, chr(18).chr(125).chr(140).chr(155).chr(168).chr(180).chr(195));

    // gps_metadata (MSG 160) & record (MSG 20) interleaved for 100s
    $messages[] = fitDefinition(4, 160, [
        [3, 4, 0x86], // enhanced_altitude
        [4, 4, 0x86], // enhanced_speed
    ]);
    $messages[] = fitDefinition(5, 20, [
        [253, 4, 0x86], // timestamp
        [3, 1, 0x02],   // hr (chest strap)
        [4, 1, 0x02],   // single-foot cadence
        [5, 4, 0x86],   // distance
        [7, 2, 0x84],   // power
        [41, 2, 0x84],  // gct (/10)
        [73, 4, 0x86],  // enhanced_speed (/1000)
        [78, 4, 0x86],  // enhanced_altitude (baro)
        [107, 1, 0x02], // is_moving
        [108, 2, 0x84], // respiration (/100)
        [136, 1, 0x02], // wrist_hr (optical)
        [143, 1, 0x02], // body_battery
    ]);

    // 0..19s: fast interval (4.5 m/s, HR=175, wrist=170, cad=90 -> 180 spm, GCT=230ms, power=400W)
    // 20..99s: easy recovery (2.8 m/s, HR drops to 155 at t=49 and 135 at t=79, cad=80 -> 160 spm, GCT=290ms, power=250W)
    for ($sec = 0; $sec < 100; $sec++) {
        $isFast = $sec < 20;
        $speed = $isFast ? 4.5 : 2.8;
        $hr = $isFast ? 175 : ($sec < 55 ? 155 : 135);
        $wristHr = $hr - 4;
        $cadSingle = $isFast ? 90 : 80;
        $gct = $isFast ? 2300 : 2900;
        $power = $isFast ? 400 : 250;
        $resp = $isFast ? 4000 : 2800;
        $baroAlt = 100.0 + ($sec * 0.05);
        $gpsAlt = 102.0 + ($sec * 0.03); // drifts by +2.0m over 100s
        $bb = max(50, 80 - intdiv($sec, 5));

        $messages[] = fitData(4,
            pack('V', (int) round(($gpsAlt + 500.0) * 5.0))
            .pack('V', (int) round($speed * 1000)),
        );
        $messages[] = fitData(5,
            pack('V', $baseFitTs + $sec)
            .chr($hr)
            .chr($cadSingle)
            .pack('V', (int) round($sec * 300))
            .pack('v', $power)
            .pack('v', $gct)
            .pack('V', (int) round($speed * 1000))
            .pack('V', (int) round(($baroAlt + 500.0) * 5.0))
            .chr(1)
            .pack('v', $resp)
            .chr($wristHr)
            .chr($bb),
        );
    }

    // MSG 312 workout interval (type 3 = active from t=0..19)
    $messages[] = fitDefinition(6, 312, [
        [0, 1, 0x00],   // type = 3 (active)
        [1, 4, 0x86],   // elapsed ms
        [2, 4, 0x86],   // timer ms
        [3, 4, 0x86],   // distance cm
        [4, 4, 0x86],   // avg_speed mm/s
        [9, 4, 0x86],   // start_time
        [15, 1, 0x02],  // avg_hr
        [16, 1, 0x02],  // max_hr
        [27, 4, 0x86],  // end_time
        [29, 2, 0x84],  // avg_cadence (/64 for running: 180 * 64 = 11520)
        [40, 2, 0x84],  // avg_power
        [67, 2, 0x84],  // wkt_step_index
        [107, 1, 0x02], // start_stamina
        [108, 1, 0x02], // end_stamina
        [109, 1, 0x02], // min_stamina
    ]);
    $messages[] = fitData(6,
        chr(3)
        .pack('V', 20000)
        .pack('V', 20000)
        .pack('V', 9000)
        .pack('V', 4500)
        .pack('V', $baseFitTs)
        .chr(175)
        .chr(178)
        .pack('V', $baseFitTs + 19)
        .pack('v', 11520)
        .pack('v', 400)
        .pack('v', 1)
        .chr(95)
        .chr(90)
        .chr(89),
    );

    // MSG 21 events: initial start (skipped), pause, recovery_hr, resume, speed_low_alert start/stop, perf_condition, final stop (skipped)
    $messages[] = fitDefinition(7, 21, [
        [253, 4, 0x86],
        [0, 1, 0x00], // event
        [1, 1, 0x00], // event_type
        [3, 4, 0x86], // data
    ]);
    $messages[] = fitData(7, pack('V', $baseFitTs).chr(0).chr(0).pack('V', 0));             // initial start (skip)
    $messages[] = fitData(7, pack('V', $baseFitTs + 10).chr(16).chr(0).pack('V', 4500));   // speed_low_alert start
    $messages[] = fitData(7, pack('V', $baseFitTs + 15).chr(16).chr(1).pack('V', 4500));   // speed_low_alert stop
    $messages[] = fitData(7, pack('V', $baseFitTs + 18).chr(39).chr(3).pack('V', 105));    // perf condition +5
    $messages[] = fitData(7, pack('V', $baseFitTs + 19).chr(0).chr(4).pack('V', 0));       // mid pause (HR=175)
    $messages[] = fitData(7, pack('V', $baseFitTs + 35).chr(21).chr(3).pack('V', 135));    // recovery_hr = 135 (drop 40)
    $messages[] = fitData(7, pack('V', $baseFitTs + 40).chr(0).chr(0).pack('V', 0));       // mid resume
    $messages[] = fitData(7, pack('V', $baseFitTs + 99).chr(0).chr(4).pack('V', 0));       // final stop (skip)

    // MSG 23 devices (start + end for deduplication) + MSG 147 sensor + MSG 104 battery
    $messages[] = fitDefinition(8, 23, [
        [0, 1, 0x02],  // device_index
        [1, 1, 0x02],  // device_type
        [2, 2, 0x84],  // manufacturer
        [3, 4, 0x86],  // serial
        [4, 2, 0x84],  // product
        [9, 1, 0x02],  // battery_pct
        [10, 2, 0x84], // battery_voltage (/256)
        [11, 1, 0x02], // battery_status
        [15, 4, 0x86], // rx_packets
        [16, 4, 0x86], // dropped_packets
        [24, 4, 0x86], // ant_device_id
        [25, 1, 0x00], // source_type
    ]);
    $messages[] = fitData(8, chr(0).chr(0).pack('v', 1).pack('V', 11111).pack('v', 4314).chr(0xFF).pack('v', 0xFFFF).chr(0xFF).pack('V', 0xFFFFFFFF).pack('V', 0xFFFFFFFF).pack('V', 0xFFFFFFFF).chr(5));
    $messages[] = fitData(8, chr(3).chr(120).pack('v', 1).pack('V', 22222).pack('v', 3299).chr(98).pack('v', 768).chr(2).pack('V', 1000).pack('V', 10).pack('V', 55555).chr(1));
    $messages[] = fitData(8, chr(3).chr(120).pack('v', 1).pack('V', 22222).pack('v', 3299).chr(97).pack('v', 768).chr(2).pack('V', 1980).pack('V', 20).pack('V', 55555).chr(1));

    $messages[] = fitDefinition(9, 104, [
        [253, 4, 0x86],
        [2, 1, 0x02], // battery_pct
        [4, 4, 0x85], // current uA (sint32)
    ]);
    $messages[] = fitData(9, pack('V', $baseFitTs).chr(85).pack('V', -100000));
    $messages[] = fitData(9, pack('V', $baseFitTs + 99).chr(80).pack('V', -120000));

    // MSG 288 weather snapshots (including sentinel -100/-1 that must be filtered out)
    $messages[] = fitDefinition(10, 288, [
        [253, 4, 0x86],
        [0, 1, 0x01], // temp sint8
        [1, 1, 0x01], // humidity sint8
    ]);
    $messages[] = fitData(10, pack('V', $baseFitTs).chr(0xFF & -100).chr(0xFF & -1));
    $messages[] = fitData(10, pack('V', $baseFitTs + 10).chr(18).chr(55));

    $parsed = (new FitParser)->parseBinary(buildFitBinary($messages));

    // Records & Series enrichments
    expect($parsed->records[0]['body_battery'])->toBe(80)
        ->and($parsed->records[0]['wrist_hr'])->toBe(171)
        ->and($parsed->records[0]['gps_altitude'])->toBe(102.0)
        ->and($parsed->series[0]['wrist_hr'])->toBe(171)
        ->and($parsed->series[0]['flight_time_ms'])->toBe(103.3) // 60000/180 - 230 = 103.3
        ->and($parsed->series[0]['duty_factor_pct'])->toBe(34.5)
        ->and(array_key_exists('is_moving', $parsed->records[0]))->toBeFalse();

    // Workout interval + HR recovery
    expect($parsed->workoutIntervals)->toHaveCount(1)
        ->and($parsed->workoutIntervals[0])->toMatchArray([
            'index' => 1,
            'type' => 'active',
            'avg_cadence' => 180,
            'hr_recovery_30s' => 20, // 175 -> 155
            'hr_recovery_60s' => 40, // 175 -> 135
        ]);

    // Events (skipping initial start & final stop)
    expect(array_column($parsed->events, 'type'))->toBe([
        'speed_alert',
        'speed_alert',
        'performance_condition',
        'pause',
        'recovery_hr',
        'resume',
    ])
        ->and($parsed->events[0])->toMatchArray(['direction' => 'low', 'event_type' => 'start', 'threshold_speed_mps' => 4.5])
        ->and($parsed->events[2]['value'])->toBe(5)
        ->and($parsed->events[4]['hr'])->toBe(135);

    // Devices deduplicated + battery telemetry merged onto recorder
    expect($parsed->devices)->toHaveCount(2)
        ->and($parsed->devices[0])->toMatchArray([
            'device_index' => 0,
            'device_role' => 'recorder',
            'manufacturer_name' => 'Garmin',
            'product_id' => 4314,
            'product_name' => 'Epix Gen 2 Pro 51mm',
            'source_type' => 'local',
            'battery_start_pct' => 85,
            'battery_end_pct' => 80,
            'battery_drain_pct' => 5,
        ])
        ->and($parsed->devices[1])->toMatchArray([
            'device_index' => 3,
            'device_role' => 'heart_rate',
            'product_id' => 3299,
            'product_name' => 'HRM-Dual',
            'battery_pct' => 97,
            'battery_voltage' => 3.0,
            'battery_status' => 'good',
            'source_type' => 'antplus',
            'dropout_rate_pct' => 1.0,
        ]);

    // Weather sentinel filtered out
    expect($parsed->weatherSnapshots)->toBe([
        ['time' => 10.0, 'temperature_c' => 18.0, 'humidity_pct' => 55],
    ]);

    // Hydration and recovery live on sessionSummary (not duplicated in sensorAnalytics)
    expect($parsed->sessionSummary)->toMatchArray([
        'sweat_loss_ml' => 800,
        'water_consumed_ml' => 500,
        'calories_consumed' => 150,
        'recovery_time_hours' => 24.0,
    ]);

    // Sensor analytics: running, sensor_quality, physiology (low-value metrics removed)
    $sa = $parsed->sensorAnalytics;
    expect($sa['running'])->toBe([
        'avg_flight_time_ms' => 88.7,
        'avg_duty_factor_pct' => 37.8,
        'body_weight_kg' => 75.0,
        'running_effectiveness' => 0.841,
    ])
        ->and($sa['sensor_quality'])->toBe([
            'hr_strap_vs_wrist' => [
                'samples' => 100,
                'mean_abs_diff_bpm' => 4.0,
                'max_diff_bpm' => 4,
                'agreement_within_5bpm_pct' => 100.0,
                'primary_is_chest_strap' => true,
            ],
            'recovery_hr_events' => [
                ['time' => 35.0, 'hr' => 135, 'drop_from_stop' => 40],
            ],
        ])
        ->and(array_key_exists('raw_record_count', $sa))->toBeFalse()
        ->and(array_key_exists('median_sample_interval_s', $sa))->toBeFalse()
        ->and(array_key_exists('respiration', $sa))->toBeFalse()
        ->and(array_key_exists('hydration', $sa))->toBeFalse()
        ->and($sa['physiology'])->toBe([
            'vo2max_precise' => 52.5,
            'epoc_load' => 120.0,
            'lthr' => 174,
        ]);
});

it('computes 1Hz cycling power curve, W-prime balance, surges, torque, quadrants, L-R drift, and MTB trail/braking analytics', function () {
    $baseFitTs = 1164655237;
    $messages = [];

    // Cycling session (sport=2) with FTP=250W, NP=240W, TSS=45.0, IF=0.96, L/R balance, grit, flow, jumps, unpaved
    $messages[] = fitDefinition(0, 18, [
        [5, 1, 0x00],   // sport = 2 (cycling)
        [6, 1, 0x00],   // sub_sport = 8 (mtb)
        [34, 2, 0x84],  // normalized_power = 240
        [35, 2, 0x84],  // tss (/10) = 450 -> 45.0
        [36, 2, 0x84],  // intensity_factor (/1000) = 960 -> 0.96
        [37, 2, 0x84],  // left_balance uint16 (0x8000 | 5100 -> 49.0% left)
        [45, 2, 0x84],  // threshold_power = 250
        [181, 4, 0x88], // grit
        [183, 2, 0x84], // jump_count
        [187, 4, 0x88], // avg_flow
        [219, 1, 0x02], // unpaved_pct
    ]);
    $messages[] = fitData(0,
        chr(2).chr(8)
        .pack('v', 240)
        .pack('v', 450)
        .pack('v', 960)
        .pack('v', 0x8000 | 5100)
        .pack('v', 250)
        .pack('g', 35.5)
        .pack('v', 2)
        .pack('g', 3.4)
        .chr(60),
    );

    // Power meter device (MSG 23) + sensor (MSG 147) with crank length 175.0mm (f9 = 130 -> 130*0.5 + 110 = 175.0)
    $messages[] = fitDefinition(1, 23, [
        [0, 1, 0x02],
        [1, 1, 0x02],
        [2, 2, 0x84],
        [24, 4, 0x86],
        [25, 1, 0x00],
    ]);
    $messages[] = fitData(1, chr(4).chr(11).pack('v', 7).pack('V', 99999).chr(1));

    $messages[] = fitDefinition(2, 147, [
        [0, 4, 0x86],
        [9, 1, 0x02],  // crank length code = 130 -> 175.0mm
        [10, 2, 0x84], // wheel_size_mm = 2100
    ]);
    $messages[] = fitData(2, pack('V', 99999).chr(130).pack('v', 2100));

    // 90 seconds of 1Hz cycling records:
    // 0..29s: 100W @ 70rpm (low power, L=47%), speed=5.0m/s, uphill (+5%)
    // 30..39s: 350W @ 95rpm (surge >= 120% FTP for 10s, L=52%), speed=8.0m/s, flat
    // 40..59s: 0W coasting @ 0rpm, speed=6.0m/s with hard braking at t=45 (6.0 -> 2.0 m/s, flow=20.0)
    // 60..79s: 260W @ 88rpm (above FTP, L=51%), speed=4.0m/s, downhill (-5%)
    // 80..89s: 0W stopped (speed=0.0m/s)
    $messages[] = fitDefinition(3, 20, [
        [253, 4, 0x86],
        [0, 4, 0x85],
        [1, 4, 0x85],
        [3, 1, 0x02],
        [4, 1, 0x02],
        [5, 4, 0x86],
        [7, 2, 0x84],
        [30, 1, 0x02],
        [73, 4, 0x86],
        [78, 4, 0x86],
        [115, 4, 0x88], // flow
    ]);

    $dist = 0.0;
    $alt = 200.0;

    for ($sec = 0; $sec < 90; $sec++) {
        if ($sec < 30) {
            $power = 100;
            $cad = 70;
            $speed = 5.0;
            $lb = 47;
            $flow = 2.0;
            $alt += 0.25;
        } elseif ($sec < 40) {
            $power = 350;
            $cad = 95;
            $speed = 8.0;
            $lb = 52;
            $flow = 3.0;
        } elseif ($sec < 60) {
            $power = 0;
            $cad = 0;
            // Realistic hard braking at t=45 (6.0 -> 2.0 -> 2.5 m/s) rather than a 1s GPS dropout
            $speed = match ($sec) {
                45 => 2.0,
                46 => 2.5,
                default => 6.0,
            };
            $lb = 50;
            $flow = $sec === 45 ? 20.0 : 4.0;
        } elseif ($sec < 80) {
            $power = 260;
            $cad = 88;
            $speed = 4.0;
            $lb = 51;
            $flow = 5.0;
            $alt -= 0.20;
        } else {
            $power = 0;
            $cad = 0;
            $speed = 0.0;
            $lb = 50;
            $flow = 0.0;
        }

        $dist += $speed;

        $messages[] = fitData(3,
            pack('V', $baseFitTs + $sec)
            .pack('V', degreesToSemicircles(-43.59 + ($sec * 0.0001)))
            .pack('V', degreesToSemicircles(172.64 + ($sec * 0.0001)))
            .chr(150)
            .chr($cad)
            .pack('V', (int) round($dist * 100))
            .pack('v', $power)
            .chr($lb)
            .pack('V', (int) round($speed * 1000))
            .pack('V', (int) round(($alt + 500.0) * 5.0))
            .pack('g', $flow),
        );
    }

    // Surface segments (MSG 312 type 42 paved t=0..39, type 34 unpaved t=40..89) & Trail section (type 50 t=40..89, tier=4)
    $messages[] = fitDefinition(4, 312, [
        [0, 1, 0x00],
        [2, 4, 0x86],
        [3, 4, 0x86],
        [9, 4, 0x86],
        [26, 4, 0x85], // vertical_speed mm/s
        [27, 4, 0x86],
        [58, 4, 0x88], // avg_flow
        [133, 1, 0x02], // difficulty_tier
    ]);
    $messages[] = fitData(4, chr(42).pack('V', 40000).pack('V', 20000).pack('V', $baseFitTs).pack('V', 0).pack('V', $baseFitTs + 39).pack('g', 2.5).chr(0xFF));
    $messages[] = fitData(4, chr(34).pack('V', 50000).pack('V', 30000).pack('V', $baseFitTs + 40).pack('V', 0).pack('V', $baseFitTs + 89).pack('g', 4.5).chr(0xFF));
    $messages[] = fitData(4, chr(50).pack('V', 50000).pack('V', 30000).pack('V', $baseFitTs + 40).pack('V', -250).pack('V', $baseFitTs + 89).pack('g', 4.5).chr(4));

    // Jump (MSG 285) at t=50 (inside trail section 1) with hang_time=0.5s -> peak_height = 0.125*9.80665*0.25 = 0.31m
    $messages[] = fitDefinition(5, 285, [
        [253, 4, 0x86],
        [0, 4, 0x88],
        [3, 4, 0x88],
        [4, 4, 0x88],
    ]);
    $messages[] = fitData(5, pack('V', $baseFitTs + 50).pack('g', 4.0).pack('g', 0.5).pack('g', 85.0));

    $parsed = (new FitParser)->parseBinary(buildFitBinary($messages));

    // Surface & trail mapping onto series + cycling derived series fields
    expect($parsed->series[10]['surface_type'])->toBe('paved')
        ->and($parsed->series[45]['surface_type'])->toBe('unpaved')
        ->and($parsed->series[45]['trail_difficulty'])->toBe(4)
        ->and($parsed->series[35]['w_prime_bal_pct'])->toBeLessThan(100.0)
        ->and($parsed->series[35]['torque_nm'])->toBe(round(350 / (2 * M_PI * (95 / 60)), 1));

    // Trail section jump_count & vertical speed
    expect($parsed->trailSections)->toHaveCount(1)
        ->and($parsed->trailSections[0]['difficulty_tier'])->toBe(4)
        ->and($parsed->trailSections[0]['vertical_speed_mps'])->toBe(-0.25)
        ->and($parsed->trailSections[0]['jump_count'])->toBe(1);

    // Jump peak_height_meters (ballistic fallback since SDK f1 is omitted)
    expect($parsed->jumps[0]['peak_height_meters'])->toBe(0.31)
        ->and($parsed->jumps[0]['peak_height_estimated'])->toBeTrue();

    // Sensor analytics & top-level 1Hz power curve
    $sa = $parsed->sensorAnalytics;
    expect($parsed->powerCurve[1])->toBe(350.0)
        ->and($parsed->powerCurve[10])->toBe(350.0)
        ->and(array_key_exists('power_curve_1hz', $sa))->toBeFalse()
        ->and($sa['cycling'])->toMatchArray([
            'pedaling_seconds' => 60.0,
            'pedaling_pct' => 66.7,
            'coasting_pct' => 22.2,
            'ftp_used' => 250.0,
            'time_above_ftp_seconds' => 30.0,
            'surges_count' => 1,
            'w_prime_assumed_kj' => 20.0,
            'crank_length_mm' => 175.0,
            'lr_balance_low_power' => 47.0,
            'lr_balance_high_power' => 51.3,
            'lr_balance_threshold_basis' => 'ftp',
        ])
        ->and(array_key_exists('coasting_seconds', $sa['cycling']))->toBeFalse()
        ->and(array_key_exists('lr_balance_first_half', $sa['cycling']))->toBeFalse()
        ->and(array_key_exists('lr_balance_second_half', $sa['cycling']))->toBeFalse()
        ->and($sa['cycling']['w_prime_min_pct'])->toBeLessThan(100.0)
        ->and($sa['cycling']['quadrant_pct']['q1_high_force_fast'])->toBe(50.0)
        ->and($sa['surface'])->toBe([
            'paved_pct' => 40.0,
            'unpaved_pct' => 60.0,
            'paved_distance_meters' => 200.0,
            'unpaved_distance_meters' => 300.0,
        ])
        ->and(array_key_exists('paved_pct', $sa['mtb']))->toBeFalse()
        ->and($sa['mtb']['max_jump_height_meters'])->toBe(0.31)
        ->and($sa['mtb']['braking_hotspots'])->not->toBeEmpty()
        ->and($sa['mtb']['braking_hotspots'][0]['time'])->toBe(45.0)
        ->and($sa['mtb']['braking_hotspots'][0]['decel_mps2'])->toBe(-4.0)
        ->and($sa['mtb']['braking_hotspots'][0]['flow'])->toBe(20.0)
        ->and($sa['climb_descent_split']['climb']['duration_seconds'])->toBe(29.0)
        ->and($sa['climb_descent_split']['descent']['duration_seconds'])->toBe(31.0);
});

it('decodes raw BPM and +100-offset HR workout targets and computes single-step 1Hz HR compliance', function () {
    $baseFitTs = 1165000000;
    $messages = [];

    // Running session with execution_score = 92
    $messages[] = fitDefinition(0, 18, [
        [5, 1, 0x00],   // sport = 1 (running)
        [8, 4, 0x86],   // total_timer_time = 20s
        [9, 4, 0x86],   // total_distance = 60.0m
        [185, 1, 0x02], // execution_score = 92
    ]);
    $messages[] = fitData(0, chr(1).pack('V', 20000).pack('V', 6000).chr(92));

    // Workout (MSG 26)
    $messages[] = fitDefinition(1, 26, [
        [8, 8, 0x07],  // name = "Base"
        [10, 4, 0x86], // duration = 20s
        [17, 8, 0x07], // target_label = "146bpm"
    ]);
    $messages[] = fitData(1, str_pad('Base', 8, "\0").pack('V', 20000).str_pad('146bpm', 8, "\0"));

    // Workout step (MSG 27): raw BPM target 133..159 (must NOT subtract 100!)
    $messages[] = fitDefinition(2, 27, [
        [254, 2, 0x84], // step_index = 0
        [1, 1, 0x00],   // duration_type = 0 (time)
        [2, 4, 0x86],   // duration_value = 20s
        [3, 1, 0x00],   // target_type = 1 (heart_rate)
        [5, 4, 0x86],   // custom_target_value_low = 133
        [6, 4, 0x86],   // custom_target_value_high = 159
        [7, 1, 0x00],   // intensity = 5 (interval)
    ]);
    $messages[] = fitData(2, pack('v', 0).chr(0).pack('V', 20000).chr(1).pack('V', 133).pack('V', 159).chr(5));

    // Laps with cumulative Garmin execution_score (lap 1: 80, lap 2: 92) and wkt_step_index = 0
    $messages[] = fitDefinition(3, 19, [
        [7, 4, 0x86],   // elapsed
        [8, 4, 0x86],   // timer
        [9, 4, 0x86],   // distance
        [71, 2, 0x84],  // wkt_step_index
        [152, 1, 0x02], // execution_score
    ]);
    $messages[] = fitData(3, pack('V', 10000).pack('V', 10000).pack('V', 3000).pack('v', 0).chr(80));
    $messages[] = fitData(3, pack('V', 10000).pack('V', 10000).pack('V', 3000).pack('v', 0).chr(92));

    // 20 1Hz records (no MSG 312 workoutIntervals -> synthesizes 1 executed step spanning [0, 19]):
    // 2 below (125 bpm), 16 in target (146 bpm), 2 above (165 bpm) -> 80.0% in, 10.0% below, 10.0% above
    $messages[] = fitDefinition(4, 20, [
        [253, 4, 0x86], // timestamp
        [3, 1, 0x02],   // hr
        [5, 4, 0x86],   // distance
        [73, 4, 0x86],  // enhanced_speed
    ]);

    for ($sec = 0; $sec < 20; $sec++) {
        $hr = $sec < 2 ? 125 : ($sec < 18 ? 146 : 165);
        $messages[] = fitData(4, pack('V', $baseFitTs + $sec).chr($hr).pack('V', $sec * 300).pack('V', 3000));
    }

    $parsed = (new FitParser)->parseBinary(buildFitBinary($messages));

    expect($parsed->sessionSummary['workout_meta'])->toMatchArray([
        'name' => 'Base',
        'description' => '146bpm',
        'target_hr_low' => 133,
        'target_hr_high' => 159,
    ])
        ->and($parsed->sessionSummary['workout_meta']['steps'][0])->toMatchArray([
            'target_type' => 'heart_rate',
            'target_low' => 133,
            'target_high' => 159,
        ]);

    $we = $parsed->sensorAnalytics['workout_execution'] ?? null;
    expect($we)->toBeArray()
        ->and($we)->toMatchArray([
            'workout_name' => 'Base',
            'description' => '146bpm',
            'planned_duration_seconds' => 20.0,
            'actual_duration_seconds' => 20.0,
            'primary_target_type' => 'heart_rate',
            'overall_in_target_pct' => 80.0,
            'overall_below_target_pct' => 10.0,
            'overall_above_target_pct' => 10.0,
            'in_target_seconds' => 16,
            'targeted_seconds' => 20,
            'speed_alert_count' => 0,
        ])
        ->and(array_key_exists('execution_score', $we))->toBeFalse()
        ->and($we['steps'])->toHaveCount(1)
        ->and($we['steps'][0])->toMatchArray([
            'step_number' => 1,
            'wkt_step_index' => 0,
            'target_type' => 'heart_rate',
            'target_low' => 133,
            'target_high' => 159,
            'actual_avg_hr' => 146,
            'actual_max_hr' => 165,
            'in_target_pct' => 80.0,
            'below_target_pct' => 10.0,
            'above_target_pct' => 10.0,
            'status' => 'on_target',
        ])
        ->and(array_key_exists('execution_score', $we['steps'][0]))->toBeFalse();

    // Verify legacy +100 offset (233..259 -> 133..159) decodes identically
    $legacyMessages = [
        fitDefinition(0, 27, [
            [254, 2, 0x84],
            [1, 1, 0x00],
            [2, 4, 0x86],
            [3, 1, 0x00],
            [5, 4, 0x86],
            [6, 4, 0x86],
            [7, 1, 0x00],
        ]),
        fitData(0, pack('v', 0).chr(0).pack('V', 600000).chr(1).pack('V', 233).pack('V', 259).chr(0)),
    ];
    $legacyParsed = (new FitParser)->parseBinary(buildFitBinary($legacyMessages));

    expect($legacyParsed->sessionSummary['workout_meta']['target_hr_low'])->toBe(133)
        ->and($legacyParsed->sessionSummary['workout_meta']['target_hr_high'])->toBe(159)
        ->and($legacyParsed->sessionSummary['workout_meta']['steps'][0])->toMatchArray([
            'target_type' => 'heart_rate',
            'target_low' => 133,
            'target_high' => 159,
        ]);
});

it('computes 1Hz multi-step pace compliance with nested repeats, lap wkt_step_index alignment, and pace alerts', function () {
    $baseFitTs = 1165100000;
    $messages = [];

    // Running session
    $messages[] = fitDefinition(0, 18, [
        [5, 1, 0x00],   // sport = 1
        [8, 4, 0x86],   // total_timer_time = 65s
        [185, 1, 0x02], // execution_score = 96
    ]);
    $messages[] = fitData(0, chr(1).pack('V', 65000).chr(96));

    // Workout (MSG 26)
    $messages[] = fitDefinition(1, 26, [
        [8, 8, 0x07],
        [10, 4, 0x86],
        [17, 16, 0x07],
    ]);
    $messages[] = fitData(1, str_pad('Sprint', 8, "\0").pack('V', 65000).str_pad('2x2x0:05@3:20/km', 16, "\0"));

    // Workout steps (MSG 27) with nested repeats:
    // 0: warmup 10s @ 2.5..2.9 m/s
    // 1: interval 5s @ 4.5..5.2 m/s
    // 2: rest 10s open
    // 3: repeat from 1 x2
    // 4: recovery 10s @ 1.9..2.5 m/s
    // 5: repeat from 1 x2
    // 6: cooldown 10s @ 2.5..2.9 m/s
    $messages[] = fitDefinition(2, 27, [
        [254, 2, 0x84],
        [1, 1, 0x00],
        [2, 4, 0x86],
        [3, 1, 0x00],
        [4, 4, 0x86],
        [5, 4, 0x86],
        [6, 4, 0x86],
        [7, 1, 0x00],
    ]);
    $messages[] = fitData(2, pack('v', 0).chr(0).pack('V', 10000).chr(0).pack('V', 0).pack('V', 2500).pack('V', 2900).chr(2));
    $messages[] = fitData(2, pack('v', 1).chr(0).pack('V', 5000).chr(0).pack('V', 0).pack('V', 4500).pack('V', 5200).chr(5));
    $messages[] = fitData(2, pack('v', 2).chr(0).pack('V', 10000).chr(2).pack('V', 0).pack('V', 0).pack('V', 0).chr(1));
    $messages[] = fitData(2, pack('v', 3).chr(6).pack('V', 1).chr(0xFF).pack('V', 2).pack('V', 0xFFFFFFFF).pack('V', 0xFFFFFFFF).chr(0));
    $messages[] = fitData(2, pack('v', 4).chr(0).pack('V', 10000).chr(0).pack('V', 0).pack('V', 1900).pack('V', 2500).chr(4));
    $messages[] = fitData(2, pack('v', 5).chr(6).pack('V', 1).chr(0xFF).pack('V', 2).pack('V', 0xFFFFFFFF).pack('V', 0xFFFFFFFF).chr(0));
    $messages[] = fitData(2, pack('v', 6).chr(0).pack('V', 10000).chr(0).pack('V', 0).pack('V', 2500).pack('V', 2900).chr(3));

    // Executed segments (65s total, Garmin skips trailing rests before recovery/cooldown):
    // 0..9s   (10s): warmup   -> 2.7 m/s (100% on_target)
    // 10..14s (5s):  sprint 1 -> 4.0 m/s (0% in, 100% below -> status: below)
    // 15..24s (10s): rest 1   -> 2.2 m/s (open)
    // 25..29s (5s):  sprint 2 -> 5.0 m/s (100% on_target)
    // 30..39s (10s): recovery -> 2.8 m/s (0% in, 100% above -> status: above)
    // 40..44s (5s):  sprint 3 -> 4.9 m/s (100% on_target)
    // 45..54s (10s): rest 2   -> 2.2 m/s (open)
    // 55..64s (10s): cooldown -> 2.6 m/s (100% on_target)
    $messages[] = fitDefinition(3, 20, [
        [253, 4, 0x86],
        [3, 1, 0x02],
        [5, 4, 0x86],
        [73, 4, 0x86],
    ]);

    $dist = 0.0;
    for ($sec = 0; $sec < 65; $sec++) {
        $speed = match (true) {
            $sec < 10 => 2.7,
            $sec < 15 => 4.0,
            $sec < 25 => 2.2,
            $sec < 30 => 5.0,
            $sec < 40 => 2.8,
            $sec < 45 => 4.9,
            $sec < 55 => 2.2,
            default => 2.6,
        };
        $dist += $speed;
        $messages[] = fitData(3, pack('V', $baseFitTs + $sec).chr(150).pack('V', (int) round($dist * 100)).pack('V', (int) round($speed * 1000)));
    }

    // Laps with exact MSG 27 wkt_step_index and execution_score
    $messages[] = fitDefinition(4, 19, [
        [7, 4, 0x86],
        [8, 4, 0x86],
        [71, 2, 0x84],
        [152, 1, 0x02],
    ]);
    $lapSpecs = [
        [10000, 0, 95],
        [5000, 1, 70],
        [10000, 2, 100],
        [5000, 1, 100],
        [10000, 4, 65],
        [5000, 1, 100],
        [10000, 2, 100],
        [10000, 6, 98],
    ];
    foreach ($lapSpecs as [$durMs, $wktIdx, $score]) {
        $messages[] = fitData(4, pack('V', $durMs).pack('V', $durMs).pack('v', $wktIdx).chr($score));
    }

    // MSG 312 workoutIntervals with Garmin's offset f67 counter (must be overridden by lap wkt_step_index!)
    $messages[] = fitDefinition(5, 312, [
        [0, 1, 0x00],
        [1, 4, 0x86],
        [2, 4, 0x86],
        [3, 4, 0x86],
        [4, 4, 0x86],
        [9, 4, 0x86],
        [27, 4, 0x86],
        [67, 2, 0x84],
    ]);
    $ivSpecs = [
        [5, 0, 9, 10000, 2700, 0],
        [3, 10, 14, 5000, 4000, 3],
        [4, 15, 24, 10000, 2200, 4],
        [3, 25, 29, 5000, 5000, 5],
        [7, 30, 39, 10000, 2800, 6],
        [3, 40, 44, 5000, 4900, 7],
        [4, 45, 54, 10000, 2200, 8],
        [6, 55, 64, 10000, 2600, 9],
    ];
    foreach ($ivSpecs as [$type, $s, $e, $durMs, $spdMm, $offsetStep]) {
        $messages[] = fitData(5,
            chr($type)
            .pack('V', $durMs)
            .pack('V', $durMs)
            .pack('V', (int) round(($durMs / 1000.0) * ($spdMm / 10.0)))
            .pack('V', $spdMm)
            .pack('V', $baseFitTs + $s)
            .pack('V', $baseFitTs + $e)
            .pack('v', $offsetStep),
        );
    }

    // MSG 21 speed_high_alert: 2 start + 2 stop -> speed_alert_count = 2
    $messages[] = fitDefinition(6, 21, [
        [253, 4, 0x86],
        [0, 1, 0x00],
        [1, 1, 0x00],
        [3, 4, 0x86],
    ]);
    $messages[] = fitData(6, pack('V', $baseFitTs + 11).chr(15).chr(0).pack('V', 4500));
    $messages[] = fitData(6, pack('V', $baseFitTs + 14).chr(15).chr(1).pack('V', 4500));
    $messages[] = fitData(6, pack('V', $baseFitTs + 32).chr(15).chr(0).pack('V', 2500));
    $messages[] = fitData(6, pack('V', $baseFitTs + 39).chr(15).chr(1).pack('V', 2500));

    $parsed = (new FitParser)->parseBinary(buildFitBinary($messages));

    $we = $parsed->sensorAnalytics['workout_execution'] ?? null;
    expect($we)->toBeArray()
        ->and($we)->toMatchArray([
            'workout_name' => 'Sprint',
            'description' => '2x2x0:05@3:20/km',
            'planned_duration_seconds' => 100.0, // warmup(10) + 2*(2*(5+10) + 10) + cooldown(10)
            'actual_duration_seconds' => 65.0,
            'primary_target_type' => 'speed',
            'in_target_seconds' => 30,  // warmup(10) + sprint2(5) + sprint3(5) + cooldown(10)
            'targeted_seconds' => 45,   // excludes the two 10s open rests
            'overall_in_target_pct' => 66.7,
            'overall_below_target_pct' => 11.1, // sprint1(5)/45
            'overall_above_target_pct' => 22.2, // recovery(10)/45
            'speed_alert_count' => 2,
        ])
        ->and(array_key_exists('execution_score', $we))->toBeFalse()
        ->and($we['steps'])->toHaveCount(8);

    // Check key steps aligned accurately to MSG 27 definitions
    expect($we['steps'][0])->toMatchArray([
        'step_number' => 1,
        'wkt_step_index' => 0,
        'intensity' => 'warmup',
        'target_type' => 'speed',
        'target_low' => 2.5,
        'target_high' => 2.9,
        'in_target_pct' => 100.0,
        'status' => 'on_target',
    ])
        ->and($we['steps'][1])->toMatchArray([
            'step_number' => 2,
            'wkt_step_index' => 1,
            'intensity' => 'active',
            'target_low' => 4.5,
            'target_high' => 5.2,
            'below_target_pct' => 100.0,
            'status' => 'below',
        ])
        ->and($we['steps'][2])->toMatchArray([
            'step_number' => 3,
            'wkt_step_index' => 2,
            'intensity' => 'rest',
            'target_type' => 'open',
            'in_target_pct' => null,
            'status' => 'open',
        ])
        ->and($we['steps'][4])->toMatchArray([
            'step_number' => 5,
            'wkt_step_index' => 4,
            'intensity' => 'recovery',
            'target_low' => 1.9,
            'target_high' => 2.5,
            'above_target_pct' => 100.0,
            'status' => 'above',
        ])
        ->and($we['steps'][7])->toMatchArray([
            'step_number' => 8,
            'wkt_step_index' => 6,
            'intensity' => 'cooldown',
            'target_low' => 2.5,
            'target_high' => 2.9,
            'in_target_pct' => 100.0,
            'status' => 'on_target',
        ]);

    // Also verify fallback expanded-step matching when laps omit wkt_step_index
    $noLapMessages = array_values(array_filter(
        $messages,
        static fn (string $msg): bool => ord($msg[0]) !== 0x44 && ord($msg[0]) !== 0x04,
    ));
    $fallbackParsed = (new FitParser)->parseBinary(buildFitBinary($noLapMessages));
    $fallbackWe = $fallbackParsed->sensorAnalytics['workout_execution'] ?? null;

    expect($fallbackWe)->toBeArray()
        ->and(array_column($fallbackWe['steps'], 'wkt_step_index'))->toBe([0, 1, 2, 1, 4, 1, 2, 6])
        ->and($fallbackWe['overall_in_target_pct'])->toBe(66.7);
});

it('resolves device roles from source-specific device types with SDK manufacturer names and scaled software versions', function () {
    $messages = [];

    $messages[] = fitDefinition(0, 20, [
        [253, 4, 0x86],
        [5, 4, 0x86],
    ]);
    $messages[] = fitData(0, pack('V', 1100000000).pack('V', 0));

    $messages[] = fitDefinition(1, 23, [
        [0, 1, 0x02],  // device_index
        [1, 1, 0x02],  // device_type (meaning depends on source_type)
        [2, 2, 0x84],  // manufacturer
        [5, 2, 0x84],  // software_version (scale 100)
        [25, 1, 0x00], // source_type
    ]);

    // [device_index, device_type, manufacturer, software_version, source_type]
    $devices = [
        [0, 0, 1, 2722, 5],    // creator
        [1, 4, 1, 2722, 5],    // local barometer
        [2, 3, 1, 2722, 5],    // local accelerometer
        [3, 10, 1, 5, 5],      // local wrist HR
        [4, 12, 1, 3603, 5],   // local sensor hub
        [5, 11, 7, 240, 1],    // ANT+ bike power (Quarq)
        [6, 1, 123, 310, 3],   // BLE heart rate (Polar)
        [7, 2, 263, 400, 3],   // BLE bike power (Favero)
    ];

    foreach ($devices as [$index, $type, $manufacturer, $softwareVersion, $source]) {
        $messages[] = fitData(1, chr($index).chr($type).pack('v', $manufacturer).pack('v', $softwareVersion).chr($source));
    }

    $parsed = (new FitParser)->parseBinary(buildFitBinary($messages));

    expect(array_column($parsed->devices, 'device_role'))->toBe([
        'recorder',
        'barometer',
        'accelerometer',
        'optical_hr',
        'sensor_hub',
        'power_meter',
        'heart_rate',
        'power_meter',
    ])
        ->and(array_column($parsed->devices, 'manufacturer_name', 'device_index'))->toMatchArray([
            5 => 'Quarq',
            6 => 'Polar',
            7 => 'Favero',
        ])
        ->and(array_column($parsed->devices, 'software_version', 'device_index'))->toMatchArray([
            0 => 27.22,
            3 => 0.05,
            5 => 2.4,
        ]);
});

it('reads lap start times directly from FIT timestamps across mid-activity pauses', function () {
    $baseFitTs = 1100000000;
    $messages = [];

    $messages[] = fitDefinition(0, 20, [
        [253, 4, 0x86],
        [5, 4, 0x86],
    ]);
    $messages[] = fitData(0, pack('V', $baseFitTs).pack('V', 0));

    $messages[] = fitDefinition(1, 19, [
        [254, 2, 0x84], // message_index
        [2, 4, 0x86],   // start_time
        [7, 4, 0x86],   // total_elapsed_time
        [8, 4, 0x86],   // total_timer_time
    ]);
    $messages[] = fitData(1, pack('v', 0).pack('V', $baseFitTs).pack('V', 100000).pack('V', 100000));
    // Second lap starts after a 30 s pause, so its start is not the sum of earlier lap durations
    $messages[] = fitData(1, pack('v', 1).pack('V', $baseFitTs + 130).pack('V', 60000).pack('V', 60000));

    $parsed = (new FitParser)->parseBinary(buildFitBinary($messages));

    expect(array_column($parsed->laps, 'start_time'))->toBe([0.0, 130.0]);
});

it('decodes extended workout step duration and target types and ignores zone-based targets without a custom range', function () {
    $messages = [];

    $messages[] = fitDefinition(0, 20, [
        [253, 4, 0x86],
        [5, 4, 0x86],
    ]);
    $messages[] = fitData(0, pack('V', 1100000000).pack('V', 0));

    $messages[] = fitDefinition(1, 27, [
        [254, 2, 0x84], // message_index
        [1, 1, 0x00],   // duration_type
        [2, 4, 0x86],   // duration_value
        [3, 1, 0x00],   // target_type
        [4, 4, 0x86],   // target_value
        [5, 4, 0x86],   // custom_target_value_low
        [6, 4, 0x86],   // custom_target_value_high
        [7, 1, 0x00],   // intensity
    ]);
    // power_lap target in watts (+1000 offset)
    $messages[] = fitData(1, pack('v', 0).chr(0).pack('V', 600000).chr(10).pack('V', 0).pack('V', 1200).pack('V', 1250).chr(0));
    // speed zone 3 target: custom low/high left at 0
    $messages[] = fitData(1, pack('v', 1).chr(0).pack('V', 300000).chr(0).pack('V', 3).pack('V', 0).pack('V', 0).chr(4));
    // repeat back to step 0 until 1 h has elapsed
    $messages[] = fitData(1, pack('v', 2).chr(7).pack('V', 0).chr(2).pack('V', 3600000).pack('V', 0).pack('V', 0).chr(0));
    // open-ended step until power drops below 150 W (intensity 6 = other)
    $messages[] = fitData(1, pack('v', 3).chr(14).pack('V', 1150).chr(2).pack('V', 0).pack('V', 0).pack('V', 0).chr(6));

    $parsed = (new FitParser)->parseBinary(buildFitBinary($messages));

    expect($parsed->sessionSummary['workout_meta']['steps'])->toBe([
        [
            'step_index' => 0,
            'intensity' => 'active',
            'duration_type' => 'time',
            'duration_value' => 600.0,
            'target_type' => 'power',
            'target_low' => 200,
            'target_high' => 250,
        ],
        [
            'step_index' => 1,
            'intensity' => 'recovery',
            'duration_type' => 'time',
            'duration_value' => 300.0,
            'target_type' => 'speed',
        ],
        [
            'step_index' => 2,
            'intensity' => 'active',
            'duration_type' => 'repeat_until_time',
            'duration_value' => 3600.0,
            'target_type' => 'open',
            'repeat_from_step' => 0,
        ],
        [
            'step_index' => 3,
            'intensity' => 'other',
            'duration_type' => 'power_less_than',
            'duration_value' => 150,
            'target_type' => 'open',
        ],
    ]);
});

it('decodes percentage FTP, percentage max-HR, and low +100-offset HR workout targets', function () {
    $baseFitTs = 1165200000;
    $messages = [];

    // zones_target (MSG 7): max_hr = 200, ftp = 300W
    $messages[] = fitDefinition(0, 7, [
        [1, 1, 0x02], // max_hr
        [3, 2, 0x84], // functional_threshold_power
    ]);
    $messages[] = fitData(0, chr(200).pack('v', 300));

    $messages[] = fitDefinition(1, 20, [
        [253, 4, 0x86],
        [5, 4, 0x86],
    ]);
    $messages[] = fitData(1, pack('V', $baseFitTs).pack('V', 0));

    $messages[] = fitDefinition(2, 27, [
        [254, 2, 0x84],
        [1, 1, 0x00],
        [2, 4, 0x86],
        [3, 1, 0x00],
        [5, 4, 0x86],
        [6, 4, 0x86],
        [7, 1, 0x00],
    ]);
    // Step 0: 70..85% max HR -> 140..170 bpm
    $messages[] = fitData(2, pack('v', 0).chr(0).pack('V', 300000).chr(1).pack('V', 70).pack('V', 85).chr(0));
    // Step 1: 85..95% FTP -> 255..285 W
    $messages[] = fitData(2, pack('v', 1).chr(0).pack('V', 300000).chr(4).pack('V', 85).pack('V', 95).chr(0));
    // Step 2: low +100-offset HR 210..220 -> 110..120 bpm
    $messages[] = fitData(2, pack('v', 2).chr(0).pack('V', 300000).chr(1).pack('V', 210).pack('V', 220).chr(2));

    $parsed = (new FitParser)->parseBinary(buildFitBinary($messages));
    $steps = $parsed->sessionSummary['workout_meta']['steps'];

    expect($steps[0])->toMatchArray(['target_type' => 'heart_rate', 'target_low' => 140, 'target_high' => 170])
        ->and($steps[1])->toMatchArray(['target_type' => 'power', 'target_low' => 255, 'target_high' => 285])
        ->and($steps[2])->toMatchArray(['target_type' => 'heart_rate', 'target_low' => 110, 'target_high' => 120]);
});

it('excludes paused records from workout target compliance and does not mark low in-target steps as on_target when the mean falls inside the range', function () {
    $baseFitTs = 1165300000;
    $messages = [];

    // Running session
    $messages[] = fitDefinition(0, 18, [
        [5, 1, 0x00],
        [8, 4, 0x86],
    ]);
    $messages[] = fitData(0, chr(1).pack('V', 20000));

    // Single HR target step: 145..155 bpm
    $messages[] = fitDefinition(1, 27, [
        [254, 2, 0x84],
        [1, 1, 0x00],
        [2, 4, 0x86],
        [3, 1, 0x00],
        [5, 4, 0x86],
        [6, 4, 0x86],
        [7, 1, 0x00],
    ]);
    $messages[] = fitData(1, pack('v', 0).chr(0).pack('V', 20000).chr(1).pack('V', 145).pack('V', 155).chr(0));

    // Pause window from t=10 to t=14 (strictly inside (10, 14) -> t=11,12,13 excluded)
    $messages[] = fitDefinition(2, 21, [
        [253, 4, 0x86],
        [0, 1, 0x00],
        [1, 1, 0x00],
        [3, 4, 0x86],
    ]);
    $messages[] = fitData(2, pack('V', $baseFitTs).chr(0).chr(0).pack('V', 0));
    $messages[] = fitData(2, pack('V', $baseFitTs + 10).chr(0).chr(4).pack('V', 0));
    $messages[] = fitData(2, pack('V', $baseFitTs + 14).chr(0).chr(0).pack('V', 0));
    $messages[] = fitData(2, pack('V', $baseFitTs + 19).chr(0).chr(4).pack('V', 0));

    // 17 active samples: 2 in target (150 bpm -> 11.8%), 6 below (130 bpm -> 35.3%), 9 above (165 bpm -> 52.9%)
    // Mean HR is ~151 bpm (inside 145..155), yet in_target_pct is only 11.8% -> must NOT be on_target!
    // Paused samples at t=11..13 have HR=150 and would artificially inflate compliance if not excluded.
    $messages[] = fitDefinition(3, 20, [
        [253, 4, 0x86],
        [3, 1, 0x02],
        [5, 4, 0x86],
    ]);

    for ($sec = 0; $sec < 20; $sec++) {
        $hr = match (true) {
            $sec >= 11 && $sec <= 13 => 150, // paused
            $sec < 2 => 150,                 // 2 in target
            $sec < 8 => 130,                 // 6 below
            default => 165,                  // 9 above (t=8,9,10,14,15,16,17,18,19)
        };
        $messages[] = fitData(3, pack('V', $baseFitTs + $sec).chr($hr).pack('V', $sec * 300));
    }

    $parsed = (new FitParser)->parseBinary(buildFitBinary($messages));
    $step = $parsed->sensorAnalytics['workout_execution']['steps'][0];

    expect($step['actual_avg_hr'])->toBe(151)
        ->and($step['in_target_pct'])->toBe(11.8)
        ->and($step['above_target_pct'])->toBe(52.9)
        ->and($step['below_target_pct'])->toBe(35.3)
        ->and($step['status'])->toBe('above');
});

it('gates sport-specific analytics and ignores single-sample GPS speed dropouts in MTB braking detection', function () {
    $baseFitTs = 1165400000;
    $messages = [];

    // Running session with running power (must NOT emit cycling analytics or w_prime_bal_pct)
    $messages[] = fitDefinition(0, 18, [
        [5, 1, 0x00],
        [45, 2, 0x84], // threshold_power = 320W
    ]);
    $messages[] = fitData(0, chr(1).pack('v', 320));

    $messages[] = fitDefinition(1, 20, [
        [253, 4, 0x86],
        [4, 1, 0x02],   // cadence
        [5, 4, 0x86],   // distance
        [7, 2, 0x84],   // power
        [41, 2, 0x84],  // gct
        [73, 4, 0x86],  // enhanced_speed
        [115, 4, 0x88], // flow (triggers MTB check)
    ]);

    for ($sec = 0; $sec < 10; $sec++) {
        // Single-sample GPS dropout at t=5 (6.0 -> 2.0 -> 6.0) must be ignored
        $speed = $sec === 5 ? 2.0 : 6.0;
        $messages[] = fitData(1, pack('V', $baseFitTs + $sec).chr(88).pack('V', $sec * 400).pack('v', 360).pack('v', 2400).pack('V', (int) round($speed * 1000)).pack('g', 3.0));
    }

    $parsed = (new FitParser)->parseBinary(buildFitBinary($messages));

    expect(array_key_exists('cycling', $parsed->sensorAnalytics))->toBeFalse()
        ->and(array_key_exists('w_prime_bal_pct', $parsed->series[5]))->toBeFalse()
        ->and($parsed->sensorAnalytics['running'])->toBeArray()
        ->and($parsed->sensorAnalytics['mtb']['braking_hotspots'] ?? [])->toBe([]);
});

it('computes 1Hz power curve across gaps and timestamp-aware normalized power for smart recording and pauses', function () {
    $baseFitTs = 1165500000;

    // Smart recording every 5 seconds for 60s (13 records @ 200W), then a 40s pause gap, then 5s recording for 60s @ 300W
    $messages = [
        fitDefinition(0, 18, [
            [5, 1, 0x00], // sport = 2 (cycling)
        ]),
        fitData(0, chr(2)),
        fitDefinition(1, 20, [
            [253, 4, 0x86],
            [7, 2, 0x84], // power
        ]),
    ];

    for ($t = 0; $t <= 60; $t += 5) {
        $messages[] = fitData(1, pack('V', $baseFitTs + $t).pack('v', 200));
    }

    for ($t = 100; $t <= 160; $t += 5) {
        $messages[] = fitData(1, pack('V', $baseFitTs + $t).pack('v', 300));
    }

    $parsed = (new FitParser)->parseBinary(buildFitBinary($messages));

    // Power curve fills <= 5s gaps (so 60s block at 300W is exact 300.0 W), while > 5s gap drops to 0W so 120s average reflects the pause
    expect($parsed->powerCurve[5])->toBe(300.0)
        ->and($parsed->powerCurve[60])->toBe(300.0)
        ->and($parsed->powerCurve[120])->toBeLessThan(250.0);

    // Timestamp-aware NP resets the 30s rolling window across the 40s pause gap instead of smearing zeros or returning null
    // Block 1 (t=0..60, 61s): 32 windows @ 200W; Block 2 (t=100..160, 61s): 32 windows @ 300W
    $expectedNp = round((((200.0 ** 4) + (300.0 ** 4)) / 2.0) ** 0.25, 1);
    $avgPower = ((13 * 200) + (13 * 300)) / 26; // 250W
    expect($parsed->sensorAnalytics['cycling']['variability_index'])->toBe(round($expectedNp / $avgPower, 3));
});

it('resolves max HR for workout targets from MSG 216 f11 and ignores f12 resting HR', function () {
    $baseFitTs = 1165600000;
    $messages = [
        fitDefinition(0, 18, [[5, 1, 0x00]]),
        fitData(0, chr(1)),
        // MSG 216 session time_in_zone: f11 = max_heart_rate (190), f12 = resting_heart_rate (105, inside [100..230] to catch regression!)
        fitDefinition(1, 216, [
            [0, 1, 0x00],
            [11, 1, 0x02], // max_heart_rate = 190
            [12, 1, 0x02], // resting_heart_rate = 105 (must NOT be used!)
            [13, 1, 0x02], // threshold_heart_rate = 172 (official SDK LTHR)
        ]),
        fitData(1, chr(18).chr(190).chr(105).chr(172)),
        // Undocumented MSG 140 with stale LTHR 165 -> must lose to official SDK MSG 216 f13 (172)
        fitDefinition(2, 140, [[65, 1, 0x02]]),
        fitData(2, chr(165)),
        fitDefinition(3, 27, [
            [254, 2, 0x84],
            [1, 1, 0x00],
            [2, 4, 0x86],
            [3, 1, 0x00],
            [5, 4, 0x86],
            [6, 4, 0x86],
            [7, 1, 0x00],
        ]),
        // 80..90% max HR -> 152..171 bpm (would be 84..95 bpm if wrongly using f12=105)
        fitData(3, pack('v', 0).chr(0).pack('V', 600000).chr(1).pack('V', 80).pack('V', 90).chr(0)),
        fitDefinition(4, 20, [[253, 4, 0x86], [3, 1, 0x02]]),
        fitData(4, pack('V', $baseFitTs).chr(145)),
    ];

    $parsed = (new FitParser)->parseBinary(buildFitBinary($messages));

    expect($parsed->sessionSummary['workout_meta']['steps'][0])->toMatchArray([
        'target_type' => 'heart_rate',
        'target_low' => 152,
        'target_high' => 171,
    ])
        ->and($parsed->sensorAnalytics['physiology']['lthr'])->toBe(172);
});

it('decodes repeat_until_time, repeat_until_distance, repeat_until_steps_cmplt, and running vs cycling cadence targets', function () {
    $stepDef = fitDefinition(1, 27, [
        [254, 2, 0x84], // step_index
        [1, 1, 0x00],   // duration_type
        [2, 4, 0x86],   // duration_value (repeat_from_step for repeat_until_*)
        [3, 1, 0x00],   // target_type
        [4, 4, 0x86],   // target_value (repeat condition for repeat_until_*)
        [5, 4, 0x86],   // custom_target_value_low
        [6, 4, 0x86],   // custom_target_value_high
        [7, 1, 0x00],   // intensity
    ]);

    // Running session (sport = 1): single-foot cadence targets 85..95 double to 170..190 spm, while >= 130 stays unchanged
    $runMessages = [
        fitDefinition(0, 18, [[5, 1, 0x00]]),
        fitData(0, chr(1)),
        $stepDef,
        fitData(1, pack('v', 0).chr(0).pack('V', 120000).chr(3).pack('V', 0).pack('V', 85).pack('V', 95).chr(0)),
        fitData(1, pack('v', 1).chr(0).pack('V', 60000).chr(3).pack('V', 0).pack('V', 170).pack('V', 180).chr(0)),
        // repeat_until_steps_cmplt: f2=0 (from step 0), f4=4 (4 repeats)
        fitData(1, pack('v', 2).chr(6).pack('V', 0).chr(2).pack('V', 4).pack('V', 0).pack('V', 0).chr(0)),
        // repeat_until_time: f2=0 (from step 0), f4=1800000 (1800.0s)
        fitData(1, pack('v', 3).chr(7).pack('V', 0).chr(2).pack('V', 1800000).pack('V', 0).pack('V', 0).chr(0)),
        // repeat_until_distance: f2=1 (from step 1), f4=500000 (5000.0m)
        fitData(1, pack('v', 4).chr(8).pack('V', 1).chr(2).pack('V', 500000).pack('V', 0).pack('V', 0).chr(0)),
    ];

    $runParsed = (new FitParser)->parseBinary(buildFitBinary($runMessages));
    $runSteps = $runParsed->sessionSummary['workout_meta']['steps'];

    expect($runSteps[0])->toMatchArray(['target_type' => 'cadence', 'target_low' => 170, 'target_high' => 190])
        ->and($runSteps[1])->toMatchArray(['target_type' => 'cadence', 'target_low' => 170, 'target_high' => 180])
        ->and($runSteps[2])->toMatchArray([
            'duration_type' => 'repeat_until_steps_cmplt',
            'duration_value' => null,
            'repeat_from_step' => 0,
            'repeat_count' => 4,
        ])
        ->and($runSteps[3])->toMatchArray([
            'duration_type' => 'repeat_until_time',
            'duration_value' => 1800.0,
            'repeat_from_step' => 0,
        ])
        ->and($runSteps[4])->toMatchArray([
            'duration_type' => 'repeat_until_distance',
            'duration_value' => 5000.0,
            'repeat_from_step' => 1,
        ]);

    // Cycling session (sport = 2): cadence target 85..95 stays raw rpm
    $bikeMessages = [
        fitDefinition(0, 18, [[5, 1, 0x00]]),
        fitData(0, chr(2)),
        $stepDef,
        fitData(1, pack('v', 0).chr(0).pack('V', 120000).chr(3).pack('V', 0).pack('V', 85).pack('V', 95).chr(0)),
    ];

    $bikeParsed = (new FitParser)->parseBinary(buildFitBinary($bikeMessages));
    expect($bikeParsed->sessionSummary['workout_meta']['steps'][0])->toMatchArray([
        'target_type' => 'cadence',
        'target_low' => 85,
        'target_high' => 95,
    ]);
});

it('prefers SDK jump height and enhanced speed over ballistic fallback and legacy speed', function () {
    $baseFitTs = 1165700000;
    $messages = [
        fitDefinition(0, 18, [[5, 1, 0x00], [6, 1, 0x00]]),
        fitData(0, chr(2).chr(8)),
        fitDefinition(1, 20, [[253, 4, 0x86], [5, 4, 0x86]]),
        fitData(1, pack('V', $baseFitTs).pack('V', 0)),
        fitDefinition(2, 285, [
            [253, 4, 0x86], // timestamp
            [0, 4, 0x88],   // distance
            [1, 4, 0x88],   // SDK height (m)
            [3, 4, 0x88],   // hang_time
            [4, 4, 0x88],   // score
            [7, 2, 0x84],   // legacy speed
            [8, 4, 0x86],   // enhanced_speed
        ]),
        // Jump 0: SDK height = 1.42 m, enhanced_speed = 9.5 m/s (overrides legacy 7.0 m/s)
        fitData(2, pack('V', $baseFitTs + 10).pack('g', 5.2).pack('g', 1.42).pack('g', 0.60).pack('g', 88.0).pack('v', 7000).pack('V', 9500)),
        // Jump 1: SDK height invalid sentinel -> falls back to ballistic 0.125*9.80665*0.5^2 = 0.31 m, legacy speed = 6.5 m/s
        fitData(2, pack('V', $baseFitTs + 20).pack('g', 3.0).pack('V', 0xFFFFFFFF).pack('g', 0.50).pack('g', 70.0).pack('v', 6500).pack('V', 0xFFFFFFFF)),
    ];

    $parsed = (new FitParser)->parseBinary(buildFitBinary($messages));

    expect($parsed->jumps)->toHaveCount(2)
        ->and($parsed->jumps[0])->toMatchArray([
            'peak_height_meters' => 1.42,
            'peak_height_estimated' => false,
            'speed' => 9.5,
        ])
        ->and($parsed->jumps[1])->toMatchArray([
            'peak_height_meters' => 0.31,
            'peak_height_estimated' => true,
            'speed' => 6.5,
        ]);
});

it('reads standard SDK device_info fields before Garmin fallbacks and resolves catalog product names', function () {
    $messages = [
        fitDefinition(0, 20, [[253, 4, 0x86], [5, 4, 0x86]]),
        fitData(0, pack('V', 1100000000).pack('V', 0)),
        fitDefinition(1, 23, [
            [0, 1, 0x02],  // device_index
            [1, 1, 0x02],  // device_type
            [2, 2, 0x84],  // manufacturer
            [4, 2, 0x84],  // product
            [9, 1, 0x02],  // Garmin battery_pct fallback
            [10, 2, 0x84], // SDK battery_voltage (/256)
            [21, 2, 0x84], // SDK ant_device_number (preferred over f24)
            [24, 4, 0x86], // Garmin sensor id fallback
            [25, 1, 0x00], // source_type
            [27, 14, 0x07], // SDK product_name string
            [32, 1, 0x02], // SDK battery_level (preferred over f9)
        ]),
        // Device with SDK f32=88 (overrides f9=42), f10=768 (3.00V), f21=12345 (overrides f24=99999), f27="Custom Sensor"
        fitData(1, chr(2).chr(11).pack('v', 7).pack('v', 9476).chr(42).pack('v', 768).pack('v', 12345).pack('V', 99999).chr(1).str_pad('Custom Sensor', 14, "\0").chr(88)),
        // Device with invalid SDK f32=0xFF & empty f27 -> falls back to Garmin f9=73 and FitHardwareCatalog productName (Edge 1050)
        fitData(1, chr(0).chr(0).pack('v', 1).pack('v', 4440).chr(73).pack('v', 0xFFFF).pack('v', 0xFFFF).pack('V', 0xFFFFFFFF).chr(5).str_repeat("\0", 14).chr(0xFF)),
        // MSG 147 sensor keyed by SDK f21=12345 -> verifies f21 was used as ant_device_id for matching!
        fitDefinition(2, 147, [
            [0, 4, 0x86],
            [9, 1, 0x02],
        ]),
        fitData(2, pack('V', 12345).chr(125)), // 125*0.5 + 110 = 172.5 mm
    ];

    $parsed = (new FitParser)->parseBinary(buildFitBinary($messages));

    expect($parsed->devices)->toHaveCount(2)
        ->and($parsed->devices[0])->toMatchArray([
            'device_index' => 0,
            'device_role' => 'recorder',
            'manufacturer_name' => 'Garmin',
            'product_id' => 4440,
            'product_name' => 'Edge 1050',
            'battery_pct' => 73,
            'source_type' => 'local',
        ])
        ->and($parsed->devices[1])->toMatchArray([
            'device_index' => 2,
            'device_role' => 'power_meter',
            'manufacturer_name' => 'Quarq',
            'product_id' => 9476,
            'product_name' => 'Custom Sensor',
            'battery_pct' => 88,
            'battery_voltage' => 3.0,
            'source_type' => 'antplus',
            'crank_length_mm' => 172.5,
        ]);
});

it('computes timestamp-aware workout compliance for sparse smart-recording intervals', function () {
    $baseFitTs = 1165800000;
    $messages = [
        fitDefinition(0, 18, [[5, 1, 0x00], [8, 4, 0x86]]),
        fitData(0, chr(1).pack('V', 25000)),
        fitDefinition(1, 27, [
            [254, 2, 0x84],
            [1, 1, 0x00],
            [2, 4, 0x86],
            [3, 1, 0x00],
            [5, 4, 0x86],
            [6, 4, 0x86],
            [7, 1, 0x00],
        ]),
        fitData(1, pack('v', 0).chr(0).pack('V', 25000).chr(1).pack('V', 140).pack('V', 160).chr(0)),
        fitDefinition(2, 20, [[253, 4, 0x86], [3, 1, 0x02], [5, 4, 0x86]]),
        // Sparse 5-second recording: t=0 (below, 1s), t=5,10,15,20 (in target, 4*5s = 20s), t=25 (above, 5s) -> 26s total, 20s in target
        fitData(2, pack('V', $baseFitTs).chr(130).pack('V', 0)),
        fitData(2, pack('V', $baseFitTs + 5).chr(150).pack('V', 1500)),
        fitData(2, pack('V', $baseFitTs + 10).chr(150).pack('V', 3000)),
        fitData(2, pack('V', $baseFitTs + 15).chr(150).pack('V', 4500)),
        fitData(2, pack('V', $baseFitTs + 20).chr(150).pack('V', 6000)),
        fitData(2, pack('V', $baseFitTs + 25).chr(170).pack('V', 7500)),
    ];

    $parsed = (new FitParser)->parseBinary(buildFitBinary($messages));
    $we = $parsed->sensorAnalytics['workout_execution'];

    expect($we['in_target_seconds'])->toBe(20)
        ->and($we['targeted_seconds'])->toBe(26)
        ->and($we['overall_in_target_pct'])->toBe(76.9)
        ->and($we['overall_below_target_pct'])->toBe(3.8)
        ->and($we['overall_above_target_pct'])->toBe(19.2);
});

it('falls back to indexed laps for multi-step workout execution and leaves surplus intervals untargeted', function () {
    $baseFitTs = 1165900000;
    $stepDef = fitDefinition(1, 27, [
        [254, 2, 0x84],
        [1, 1, 0x00],
        [2, 4, 0x86],
        [3, 1, 0x00],
        [5, 4, 0x86],
        [6, 4, 0x86],
        [7, 1, 0x00],
    ]);

    // Case 1: Multi-step workout WITHOUT MSG 312 workoutIntervals, WITH indexed laps (including 0x8000 flag bit on f71!)
    $lapFallbackMessages = [
        fitDefinition(0, 18, [[5, 1, 0x00], [8, 4, 0x86]]),
        fitData(0, chr(1).pack('V', 20000)),
        $stepDef,
        fitData(1, pack('v', 0).chr(0).pack('V', 10000).chr(0).pack('V', 2500).pack('V', 3000).chr(2)), // warmup
        fitData(1, pack('v', 1).chr(0).pack('V', 10000).chr(0).pack('V', 4500).pack('V', 5000).chr(5)), // interval
        fitDefinition(2, 19, [
            [2, 4, 0x86],  // start_time
            [7, 4, 0x86],  // elapsed
            [8, 4, 0x86],  // timer
            [23, 1, 0x00], // intensity
            [71, 2, 0x84], // wkt_step_index (with flag bit 0x8000 masked out!)
        ]),
        fitData(2, pack('V', $baseFitTs).pack('V', 10000).pack('V', 10000).chr(2).pack('v', 0x8000 | 0)),
        fitData(2, pack('V', $baseFitTs + 10).pack('V', 10000).pack('V', 10000).chr(5).pack('v', 0x8000 | 1)),
        fitDefinition(3, 20, [[253, 4, 0x86], [73, 4, 0x86]]),
    ];

    for ($sec = 0; $sec < 20; $sec++) {
        $speedMm = $sec < 10 ? 2800 : 4800;
        $lapFallbackMessages[] = fitData(3, pack('V', $baseFitTs + $sec).pack('V', $speedMm));
    }

    $lapParsed = (new FitParser)->parseBinary(buildFitBinary($lapFallbackMessages));
    $lapWe = $lapParsed->sensorAnalytics['workout_execution'];

    expect($lapParsed->laps[0]['wkt_step_index'])->toBe(0)
        ->and($lapParsed->laps[1]['wkt_step_index'])->toBe(1)
        ->and($lapWe['steps'])->toHaveCount(2)
        ->and($lapWe['steps'][0])->toMatchArray(['wkt_step_index' => 0, 'in_target_pct' => 100.0, 'status' => 'on_target'])
        ->and($lapWe['steps'][1])->toMatchArray(['wkt_step_index' => 1, 'in_target_pct' => 100.0, 'status' => 'on_target'])
        ->and($lapWe['in_target_seconds'])->toBe(20)
        ->and($lapWe['targeted_seconds'])->toBe(20);

    // Case 2: Surplus MSG 312 interval after expanded plan finishes must remain untargeted (null wkt_step_index & target_type)
    $surplusMessages = [
        fitDefinition(0, 18, [[5, 1, 0x00], [8, 4, 0x86]]),
        fitData(0, chr(1).pack('V', 30000)),
        $stepDef,
        fitData(1, pack('v', 0).chr(0).pack('V', 10000).chr(0).pack('V', 2500).pack('V', 3000).chr(2)), // warmup
        fitData(1, pack('v', 1).chr(0).pack('V', 10000).chr(0).pack('V', 4500).pack('V', 5000).chr(5)), // active/interval
        fitDefinition(2, 312, [
            [0, 1, 0x00],
            [1, 4, 0x86],
            [2, 4, 0x86],
            [9, 4, 0x86],
            [27, 4, 0x86],
        ]),
        fitData(2, chr(5).pack('V', 10000).pack('V', 10000).pack('V', $baseFitTs).pack('V', $baseFitTs + 9)),       // warmup -> step 0
        fitData(2, chr(3).pack('V', 10000).pack('V', 10000).pack('V', $baseFitTs + 10).pack('V', $baseFitTs + 19)), // active -> step 1
        fitData(2, chr(3).pack('V', 10000).pack('V', 10000).pack('V', $baseFitTs + 20).pack('V', $baseFitTs + 29)), // surplus active -> untargeted!
        fitDefinition(3, 20, [[253, 4, 0x86], [73, 4, 0x86]]),
    ];

    for ($sec = 0; $sec < 30; $sec++) {
        $surplusMessages[] = fitData(3, pack('V', $baseFitTs + $sec).pack('V', 4700));
    }

    $surplusParsed = (new FitParser)->parseBinary(buildFitBinary($surplusMessages));
    $surplusSteps = $surplusParsed->sensorAnalytics['workout_execution']['steps'];

    expect($surplusSteps)->toHaveCount(3)
        ->and($surplusSteps[0]['wkt_step_index'])->toBe(0)
        ->and($surplusSteps[1]['wkt_step_index'])->toBe(1)
        ->and($surplusSteps[2]['wkt_step_index'])->toBeNull()
        ->and($surplusSteps[2]['target_type'])->toBeNull()
        ->and($surplusSteps[2]['status'])->toBe('open');
});

it('gates running analytics strictly to running, excludes road rides with <1% unpaved from surface/mtb, ranks braking purely by decel, includes zero flow in terrain, omits zero calories_consumed, and ignores ski_lift split 28', function () {
    $baseFitTs = 1166000000;

    // 1. Rowing (sport = 15) with cadence & GCT must NOT receive running analytics
    $rowingMessages = [
        fitDefinition(0, 18, [[5, 1, 0x00]]),
        fitData(0, chr(15)),
        fitDefinition(1, 20, [[253, 4, 0x86], [4, 1, 0x02], [41, 2, 0x84], [73, 4, 0x86], [7, 2, 0x84]]),
        fitData(1, pack('V', $baseFitTs).chr(175).pack('v', 2400).pack('V', 4000).pack('v', 250)),
    ];
    $rowingParsed = (new FitParser)->parseBinary(buildFitBinary($rowingMessages));
    expect(array_key_exists('running', $rowingParsed->sensorAnalytics))->toBeFalse()
        ->and(array_key_exists('flight_time_ms', $rowingParsed->series[0]))->toBeFalse();

    // 2. Road cycling (sport=2, sub_sport=7) with 0.2% unpaved jitter, calories_consumed=0, and split type 28 (ski_lift)
    $roadMessages = [
        fitDefinition(0, 18, [[5, 1, 0x00], [6, 1, 0x00], [177, 2, 0x84]]),
        fitData(0, chr(2).chr(7).pack('v', 0)),
        fitDefinition(1, 20, [[253, 4, 0x86], [5, 4, 0x86], [73, 4, 0x86], [7, 2, 0x84]]),
        fitData(1, pack('V', $baseFitTs).pack('V', 0).pack('V', 9000).pack('v', 220)),
        fitData(1, pack('V', $baseFitTs + 1).pack('V', 900).pack('V', 5000).pack('v', 220)),
        fitData(1, pack('V', $baseFitTs + 2).pack('V', 1400).pack('V', 5000).pack('v', 220)),
        fitDefinition(2, 312, [[0, 1, 0x00], [2, 4, 0x86], [3, 4, 0x86], [9, 4, 0x86], [27, 4, 0x86]]),
        fitData(2, chr(42).pack('V', 100000).pack('V', 1000000).pack('V', $baseFitTs).pack('V', $baseFitTs + 100)), // 10,000m paved
        fitData(2, chr(34).pack('V', 2000).pack('V', 2000).pack('V', $baseFitTs + 100).pack('V', $baseFitTs + 102)), // 20m unpaved (0.2%)
        fitData(2, chr(28).pack('V', 30000).pack('V', 0).pack('V', $baseFitTs + 102).pack('V', $baseFitTs + 132)), // ski_lift_split (NOT idle!)
        fitData(2, chr(22).pack('V', 15000).pack('V', 0).pack('V', $baseFitTs + 132).pack('V', $baseFitTs + 147)), // rwd_stand (idle)
    ];
    $roadParsed = (new FitParser)->parseBinary(buildFitBinary($roadMessages));
    expect(array_key_exists('calories_consumed', $roadParsed->sessionSummary))->toBeFalse()
        ->and(array_key_exists('surface', $roadParsed->sensorAnalytics))->toBeFalse()
        ->and(array_key_exists('mtb', $roadParsed->sensorAnalytics))->toBeFalse()
        ->and($roadParsed->runWalkSegments)->toHaveCount(1)
        ->and($roadParsed->runWalkSegments[0]['type'])->toBe('idle')
        ->and($roadParsed->runWalkSegments[0]['duration_seconds'])->toBe(15.0);

    // 3. MTB ride: braking ranked purely by abs(decel) (not flow) & climb_descent_split avg_flow includes zeros
    $mtbMessages = [
        fitDefinition(0, 18, [[5, 1, 0x00], [6, 1, 0x00]]),
        fitData(0, chr(2).chr(8)),
        fitDefinition(1, 20, [[253, 4, 0x86], [5, 4, 0x86], [73, 4, 0x86], [78, 4, 0x86], [115, 4, 0x88]]),
    ];

    // 60s flat ride:
    // t=10: mild braking -2.0 m/s^2 with huge flow 80.0
    // t=40: sharp braking -4.5 m/s^2 with low flow 1.0 -> MUST rank #1!
    // Flow alternates 0.0 and 4.0 on non-braking ticks -> avg_flow includes zeros
    $dist = 0.0;
    for ($sec = 0; $sec < 60; $sec++) {
        $speed = match ($sec) {
            10, 11 => 4.0,  // drop 6.0 -> 4.0 (-2.0 m/s^2)
            40, 41 => 1.5,  // drop 6.0 -> 1.5 (-4.5 m/s^2)
            default => 6.0,
        };
        $flow = match ($sec) {
            10 => 80.0,
            40 => 1.0,
            default => ($sec % 2 === 0 ? 0.0 : 4.0),
        };
        $dist += $speed;
        $mtbMessages[] = fitData(1, pack('V', $baseFitTs + $sec).pack('V', (int) round($dist * 100)).pack('V', (int) round($speed * 1000)).pack('V', 3000).pack('g', $flow));
    }

    $mtbParsed = (new FitParser)->parseBinary(buildFitBinary($mtbMessages));
    $hotspots = $mtbParsed->sensorAnalytics['mtb']['braking_hotspots'];
    $flatAvgFlow = $mtbParsed->sensorAnalytics['climb_descent_split']['flat']['avg_flow'];
    $expectedAvgFlow = round(array_sum(array_map(static fn (array $r): float => $r['flow'] ?? 0.0, $mtbParsed->records)) / count($mtbParsed->records), 2);

    expect($hotspots[0]['time'])->toBe(40.0)
        ->and($hotspots[0]['decel_mps2'])->toBe(-4.5)
        ->and($hotspots[1]['time'])->toBe(10.0)
        ->and($hotspots[1]['decel_mps2'])->toBe(-2.0)
        ->and($flatAvgFlow)->toBe($expectedAvgFlow);
});

it('keeps grit per-second scale consistent between short and long downsampled rides', function () {
    $baseFitTs = 1166100000;
    $makeRide = static function (int $seconds) use ($baseFitTs): ActivityStreamData {
        $messages = [
            fitDefinition(0, 18, [[5, 1, 0x00], [6, 1, 0x00]]),
            fitData(0, chr(2).chr(8)),
            fitDefinition(1, 20, [[253, 4, 0x86], [114, 4, 0x88]]),
        ];

        for ($sec = 0; $sec < $seconds; $sec++) {
            $messages[] = fitData(1, pack('V', $baseFitTs + $sec).pack('g', 3.5));
        }

        return (new FitParser)->parseBinary(buildFitBinary($messages));
    };

    $shortRide = $makeRide(300);  // <= 600 points (no downsampling)
    $longRide = $makeRide(1200);  // > 600 points (downsampled to 600)

    expect($shortRide->series[100]['grit'])->toBe(3.5)
        ->and($longRide->series[100]['grit'])->toBe(3.5);
});
