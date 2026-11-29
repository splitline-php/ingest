<?php

declare(strict_types=1);

use Splitline\Parsers\Fit\FitParser;

function loadRealFitFixture(string $filename): string
{
    $path = __DIR__.'/../../Fixtures/Fit/'.$filename;
    $bytes = file_get_contents($path);

    expect($bytes)->toBeString();

    return $bytes;
}

it('parses the real Garmin sprint running workout fixture with multi-step compliance, devices, and performance condition', function () {
    $parsed = (new FitParser)->parseBinary(loadRealFitFixture('sprint_run_workout.fit'));

    expect($parsed->sessionMetadata)->toMatchArray([
        'sport_id' => 1,
        'sub_sport_id' => 0,
        'total_distance' => 7191.11,
        'manufacturer_id' => 1,
        'product_id' => 4314,
    ])
        ->and($parsed->sessionSummary['workout_meta'])->toMatchArray([
            'name' => 'Sprint',
            'description' => '2x3x0:15@3:20/km',
        ])
        ->and($parsed->sessionSummary['workout_meta']['steps'][3])->toMatchArray([
            'duration_type' => 'repeat_until_steps_cmplt',
            'duration_value' => null,
            'repeat_from_step' => 1,
            'repeat_count' => 3,
        ])
        ->and($parsed->sessionSummary['workout_meta']['steps'][5])->toMatchArray([
            'duration_type' => 'repeat_until_steps_cmplt',
            'duration_value' => null,
            'repeat_from_step' => 1,
            'repeat_count' => 2,
        ]);

    // Multi-step workout execution compliance (no Garmin execution_score, exact 13 executed steps)
    $we = $parsed->sensorAnalytics['workout_execution'];
    expect($we)->toMatchArray([
        'workout_name' => 'Sprint',
        'description' => '2x3x0:15@3:20/km',
        'planned_duration_seconds' => 3270.0,
        'actual_duration_seconds' => 2625.5,
        'primary_target_type' => 'speed',
        'speed_alert_count' => 2,
    ])
        ->and(array_key_exists('execution_score', $we))->toBeFalse()
        ->and($we['steps'])->toHaveCount(13)
        ->and(array_column($we['steps'], 'wkt_step_index'))->toBe([0, 1, 2, 1, 2, 1, 4, 1, 2, 1, 2, 1, 6])
        ->and($we['overall_in_target_pct'])->toBeGreaterThan(85.0)->toBeLessThan(95.0);

    // Performance condition dual encoding matches between event=39 (100+PC) and record f90 (signed sint8)
    $pcEvent = array_find(
        $parsed->events,
        static fn (array $e): bool => $e['type'] === 'performance_condition',
    );
    $firstPcRecord = array_find(
        $parsed->records,
        static fn (array $r): bool => isset($r['performance_condition']),
    );
    expect($pcEvent)->not->toBeNull()
        ->and($pcEvent['value'])->toBe(4)
        ->and($firstPcRecord)->not->toBeNull()
        ->and($firstPcRecord['performance_condition'])->toBe(4);

    // Device catalog product names, battery voltage, and HR strap vs wrist sensor quality
    $devicesByRole = array_column($parsed->devices, null, 'device_role');
    expect($devicesByRole['recorder'])->toMatchArray([
        'manufacturer_name' => 'Garmin',
        'product_id' => 4314,
        'product_name' => 'Epix Gen 2 Pro 51mm',
        'source_type' => 'local',
        'battery_start_pct' => 84,
        'battery_end_pct' => 82,
        'battery_drain_pct' => 2,
    ])
        ->and($devicesByRole['heart_rate'])->toMatchArray([
            'manufacturer_name' => 'Garmin',
            'product_id' => 3299,
            'product_name' => 'HRM-Dual',
            'battery_voltage' => 2.99,
            'source_type' => 'antplus',
        ])
        ->and($devicesByRole['gps']['product_name'])->toBe('GNSS')
        ->and($parsed->sensorAnalytics['running']['body_weight_kg'])->toBe(87.2)
        ->and($parsed->sensorAnalytics['sensor_quality']['hr_strap_vs_wrist']['primary_is_chest_strap'])->toBeTrue()
        ->and($parsed->sensorAnalytics['physiology'])->toBe([
            'vo2max_precise' => 46.6,
            'epoc_load' => 154.3,
            'lthr' => 177,
        ])
        ->and(array_key_exists('cycling', $parsed->sensorAnalytics))->toBeFalse()
        ->and(array_key_exists('mtb', $parsed->sensorAnalytics))->toBeFalse()
        ->and(array_key_exists('respiration', $parsed->sensorAnalytics))->toBeFalse();
});

it('parses the real Garmin base HR running workout fixture decoding raw BPM 133..159 target range', function () {
    $parsed = (new FitParser)->parseBinary(loadRealFitFixture('base_run_hr_workout.fit'));

    expect($parsed->sessionSummary['workout_meta'])->toMatchArray([
        'name' => 'Base',
        'description' => '146bpm',
        'target_hr_low' => 133,
        'target_hr_high' => 159,
    ])
        ->and($parsed->sessionSummary['workout_meta']['steps'])->toHaveCount(1)
        ->and($parsed->sessionSummary['workout_meta']['steps'][0])->toMatchArray([
            'step_index' => 0,
            'duration_type' => 'time',
            'duration_value' => 1980.0,
            'target_type' => 'heart_rate',
            'target_low' => 133,
            'target_high' => 159,
        ]);

    $we = $parsed->sensorAnalytics['workout_execution'];
    expect($we)->toMatchArray([
        'workout_name' => 'Base',
        'description' => '146bpm',
        'planned_duration_seconds' => 1980.0,
        'actual_duration_seconds' => 1983.0,
        'primary_target_type' => 'heart_rate',
        'speed_alert_count' => 0,
    ])
        ->and($we['steps'])->toHaveCount(1)
        ->and($we['overall_in_target_pct'])->toBeGreaterThan(90.0)
        ->and($we['steps'][0]['status'])->toBe('on_target')
        ->and($parsed->sensorAnalytics['running']['body_weight_kg'])->toBe(87.5);
});

it('parses the real Garmin MTB fixture with 30 jumps, flow ~3.26, decoupled surface, pure-decel braking, and omitted zero calories_consumed', function () {
    $parsed = (new FitParser)->parseBinary(loadRealFitFixture('mtb_jumps_trail.fit'));

    expect($parsed->sessionMetadata)->toMatchArray([
        'sport_id' => 2,
        'sub_sport_id' => 8,
        'product_id' => 4440,
    ])
        ->and($parsed->sessionSummary)->toMatchArray([
            'grit' => 70.47,
            'avg_flow' => 3.26,
            'jump_count' => 30,
            'water_consumed_ml' => 1312,
        ])
        ->and(array_key_exists('calories_consumed', $parsed->sessionSummary))->toBeFalse()
        ->and($parsed->jumps)->toHaveCount(30)
        ->and($parsed->jumps[0]['peak_height_estimated'])->toBeTrue();

    $sa = $parsed->sensorAnalytics;
    expect($sa['surface'])->toBe([
        'paved_pct' => 54.6,
        'unpaved_pct' => 45.4,
        'paved_distance_meters' => 22093.62,
        'unpaved_distance_meters' => 18401.13,
    ])
        ->and($sa['mtb'])->toMatchArray([
            'total_air_time_seconds' => 11.54,
            'max_jump_distance_meters' => 4.33,
            'max_jump_hang_seconds' => 0.54,
            'max_jump_height_meters' => 0.36,
            'avg_jump_score' => 73.9,
        ])
        ->and(array_key_exists('paved_pct', $sa['mtb']))->toBeFalse()
        ->and($sa['mtb']['braking_hotspots'][0]['time'])->toBe(7711.0)
        ->and($sa['mtb']['braking_hotspots'][0]['decel_mps2'])->toBe(-4.79)
        ->and(array_key_exists('running', $sa))->toBeFalse();

    $devicesByRole = array_column($parsed->devices, null, 'device_role');
    expect($devicesByRole['recorder']['product_name'])->toBe('Edge 1050')
        ->and($devicesByRole['heart_rate']['product_name'])->toBe('HRM-Dual')
        ->and($devicesByRole['gps']['product_name'])->toBe('GNSS');
});

it('parses the real Garmin road cycling dual-power fixture with peak power 1075W, FTP 265W, Quarq power meter, negative performance condition, and no mtb/surface sections', function () {
    $parsed = (new FitParser)->parseBinary(loadRealFitFixture('road_cycling_dual_power.fit'));

    expect($parsed->sessionMetadata)->toMatchArray([
        'sport_id' => 2,
        'sub_sport_id' => 7,
        'max_power' => 1075.0,
        'product_id' => 4440,
    ])
        ->and($parsed->sessionSummary)->toMatchArray([
            'ftp' => 265.0,
            'threshold_power' => 265.0,
            'normalized_power' => 188.0,
            'left_balance' => 48.53,
        ])
        ->and($parsed->powerCurve[1])->toBe(1075.0)
        ->and($parsed->powerCurve[5])->toBe(1015.4)
        ->and($parsed->powerCurve[30])->toBe(500.9);

    $sa = $parsed->sensorAnalytics;
    expect(array_key_exists('mtb', $sa))->toBeFalse()
        ->and(array_key_exists('surface', $sa))->toBeFalse()
        ->and(array_key_exists('running', $sa))->toBeFalse()
        ->and($sa['cycling'])->toMatchArray([
            'ftp_used' => 265.0,
            'variability_index' => 1.424,
            'max_torque_nm' => 144.0,
            'crank_length_mm' => 172.5,
            'lr_balance_threshold_basis' => 'ftp',
        ])
        ->and(array_key_exists('lr_balance_first_half', $sa['cycling']))->toBeFalse()
        ->and(array_key_exists('lr_balance_second_half', $sa['cycling']))->toBeFalse()
        ->and($sa['physiology'])->toBe([
            'vo2max_precise' => 41.47,
            'epoc_load' => 263.3,
            'lthr' => 166, // Official SDK MSG 216 f13 overrides stale MSG 140 f65 (172)
        ]);

    // Verify negative performance condition (-9) matches identically across event=39 and record f90
    expect($parsed->events)->toBe([
        ['time' => 415.0, 'type' => 'performance_condition', 'value' => -9],
    ]);
    $firstPcRecord = array_find(
        $parsed->records,
        static fn (array $r): bool => isset($r['performance_condition']),
    );
    expect($firstPcRecord)->not->toBeNull()
        ->and($firstPcRecord['performance_condition'])->toBe(-9);

    $devicesByRole = array_column($parsed->devices, null, 'device_role');
    expect($devicesByRole['recorder']['product_name'])->toBe('Edge 1050')
        ->and($devicesByRole['power_meter'])->toMatchArray([
            'manufacturer_name' => 'Quarq',
            'product_id' => 9476,
            'battery_voltage' => 2.78,
            'source_type' => 'antplus',
            'crank_length_mm' => 172.5,
            'wheel_size_mm' => 2096,
        ]);
});
