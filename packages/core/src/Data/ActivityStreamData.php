<?php

declare(strict_types=1);

namespace Splitline\Core\Data;

/**
 * Canonical parsed telemetry stream returned by binary FIT and activity stream parsers.
 *
 * @phpstan-type FitRecord array{
 *     time: float,
 *     distance: ?float,
 *     altitude: ?float,
 *     speed: ?float,
 *     hr: ?int,
 *     cadence: ?int,
 *     power: ?int,
 *     lat: ?float,
 *     lng: ?float,
 *     gap_speed?: float,
 *     stamina?: int,
 *     stamina_potential?: int,
 *     performance_condition?: int,
 *     stride_length?: float,
 *     vertical_oscillation?: float,
 *     vertical_ratio?: float,
 *     gct?: float,
 *     respiration?: float,
 *     temperature?: float,
 *     left_balance?: float,
 *     left_te?: float,
 *     right_te?: float,
 *     left_ps?: float,
 *     right_ps?: float,
 *     grit?: float,
 *     flow?: float,
 *     body_battery?: int,
 *     wrist_hr?: int,
 *     gps_altitude?: float,
 *     surface_type?: string,
 *     trail_difficulty?: int,
 *     w_prime_bal_pct?: float,
 *     torque_nm?: float,
 *     flight_time_ms?: float,
 *     duty_factor_pct?: float
 * }
 * @phpstan-type FitSeriesPoint array{
 *     time: float,
 *     distance: ?float,
 *     altitude: ?float,
 *     speed: ?float,
 *     hr: ?int,
 *     cadence: ?int,
 *     power: ?int,
 *     grade: ?float,
 *     lat: ?float,
 *     lng: ?float,
 *     gap_speed?: float,
 *     stamina?: int,
 *     stamina_potential?: int,
 *     performance_condition?: int,
 *     stride_length?: float,
 *     vertical_oscillation?: float,
 *     vertical_ratio?: float,
 *     gct?: float,
 *     respiration?: float,
 *     temperature?: float,
 *     left_balance?: float,
 *     left_te?: float,
 *     right_te?: float,
 *     left_ps?: float,
 *     right_ps?: float,
 *     grit?: float,
 *     flow?: float,
 *     body_battery?: int,
 *     wrist_hr?: int,
 *     gps_altitude?: float,
 *     surface_type?: string,
 *     trail_difficulty?: int,
 *     w_prime_bal_pct?: float,
 *     torque_nm?: float,
 *     flight_time_ms?: float,
 *     duty_factor_pct?: float
 * }
 * @phpstan-type FitLap array{
 *     lap: int,
 *     start_time?: float,
 *     distance_meters: ?float,
 *     duration_seconds: ?float,
 *     elapsed_seconds: ?float,
 *     avg_speed: ?float,
 *     gap_seconds_per_km: ?float,
 *     avg_hr: ?int,
 *     max_hr: ?int,
 *     avg_cadence: ?int,
 *     avg_power: ?int,
 *     elevation_gain: ?float,
 *     elevation_loss: ?float,
 *     intensity?: string,
 *     normalized_power?: int,
 *     max_power?: int,
 *     max_speed?: float,
 *     total_work?: float,
 *     calories?: int,
 *     max_cadence?: int,
 *     avg_vertical_oscillation?: float,
 *     avg_vertical_ratio?: float,
 *     avg_ground_contact_time?: float,
 *     avg_stride_length?: float,
 *     avg_respiration_rate?: float,
 *     max_respiration_rate?: float,
 *     avg_temperature?: float,
 *     left_balance?: float,
 *     grit?: float,
 *     avg_flow?: float,
 *     jump_count?: int,
 *     unpaved_pct?: float,
 *     execution_score?: int,
 *     wkt_step_index?: int,
 *     hr_zones?: list<float|null>,
 *     power_zones?: list<float|null>
 * }
 * @phpstan-type FitKmSplit array{
 *     km: int,
 *     distance_meters: float,
 *     duration_seconds: float,
 *     avg_speed: float,
 *     pace_seconds_per_km: float,
 *     gap_seconds_per_km: ?float,
 *     avg_hr: ?int,
 *     avg_cadence: ?int,
 *     avg_power: ?int,
 *     elevation_gain: float,
 *     elevation_loss: float,
 *     avg_grade: float
 * }
 * @phpstan-type FitRunWalkSegment array{
 *     type: string,
 *     start_time: float,
 *     end_time: float,
 *     duration_seconds: float,
 *     distance_meters: float
 * }
 * @phpstan-type FitJumpEvent array{
 *     time: float,
 *     distance_meters: float,
 *     hang_time_seconds: float,
 *     score: float,
 *     speed: ?float,
 *     lat: ?float,
 *     lng: ?float,
 *     peak_height_meters?: float,
 *     peak_height_estimated?: bool
 * }
 * @phpstan-type FitWorkoutInterval array{
 *     index: int,
 *     type: string,
 *     start_time: float,
 *     end_time: float,
 *     duration_seconds: float,
 *     elapsed_seconds: float,
 *     distance_meters: float,
 *     avg_speed: ?float,
 *     max_speed: ?float,
 *     gap_seconds_per_km: ?float,
 *     avg_hr: ?int,
 *     max_hr: ?int,
 *     avg_power: ?int,
 *     max_power: ?int,
 *     normalized_power: ?int,
 *     avg_cadence: ?int,
 *     avg_vertical_oscillation: ?float,
 *     avg_vertical_ratio: ?float,
 *     avg_ground_contact_time: ?float,
 *     avg_stride_length: ?float,
 *     elevation_gain: ?float,
 *     elevation_loss: ?float,
 *     start_stamina: ?int,
 *     end_stamina: ?int,
 *     min_stamina: ?int,
 *     hr_recovery_30s?: int,
 *     hr_recovery_60s?: int
 * }
 * @phpstan-type FitSurfaceSegment array{
 *     surface: string,
 *     start_time: float,
 *     end_time: float,
 *     duration_seconds: float,
 *     distance_meters: float,
 *     avg_speed: ?float,
 *     max_speed: ?float,
 *     avg_hr: ?int,
 *     max_hr: ?int,
 *     avg_power: ?int,
 *     avg_flow: ?float,
 *     elevation_gain: ?float,
 *     elevation_loss: ?float,
 *     start_lat: ?float,
 *     start_lng: ?float,
 *     end_lat: ?float,
 *     end_lng: ?float
 * }
 * @phpstan-type FitTrailSection array{
 *     index: int,
 *     difficulty_tier: ?int,
 *     start_time: float,
 *     end_time: float,
 *     duration_seconds: float,
 *     distance_meters: float,
 *     avg_speed: ?float,
 *     max_speed: ?float,
 *     vertical_speed_mps: ?float,
 *     avg_hr: ?int,
 *     max_hr: ?int,
 *     avg_flow: ?float,
 *     elevation_gain: ?float,
 *     elevation_loss: ?float,
 *     start_lat: ?float,
 *     start_lng: ?float,
 *     end_lat: ?float,
 *     end_lng: ?float,
 *     jump_count: int
 * }
 * @phpstan-type FitEvent array{
 *     time: float,
 *     type: string,
 *     hr?: int,
 *     direction?: string,
 *     event_type?: string,
 *     threshold_speed_mps?: float,
 *     value?: int
 * }
 * @phpstan-type FitDeviceInfo array{
 *     device_index: int,
 *     device_role: string,
 *     manufacturer_name?: string,
 *     product_id?: int,
 *     product_name?: string,
 *     serial_number?: int,
 *     software_version?: float,
 *     battery_pct?: int,
 *     battery_voltage?: float,
 *     battery_status?: string,
 *     source_type?: string,
 *     dropout_rate_pct?: float,
 *     crank_length_mm?: float,
 *     wheel_size_mm?: int,
 *     battery_start_pct?: int,
 *     battery_end_pct?: int,
 *     battery_drain_pct?: int
 * }
 * @phpstan-type FitWeatherSnapshot array{
 *     time: float,
 *     temperature_c: float,
 *     humidity_pct: int
 * }
 * @phpstan-type FitWorkoutExecutionStep array{
 *     step_number: int,
 *     wkt_step_index: ?int,
 *     intensity: string,
 *     start_time: float,
 *     end_time: float,
 *     planned_duration_seconds: ?float,
 *     actual_duration_seconds: float,
 *     distance_meters: float,
 *     target_type: 'speed'|'heart_rate'|'power'|'cadence'|'open'|null,
 *     target_low: float|int|null,
 *     target_high: float|int|null,
 *     actual_avg_speed: ?float,
 *     actual_max_speed: ?float,
 *     actual_gap_seconds_per_km: ?float,
 *     actual_avg_hr: ?int,
 *     actual_max_hr: ?int,
 *     actual_avg_power: ?int,
 *     actual_max_power: ?int,
 *     actual_avg_cadence: ?int,
 *     actual_gct: ?float,
 *     actual_stride_length: ?float,
 *     actual_vertical_ratio: ?float,
 *     in_target_pct: ?float,
 *     below_target_pct: ?float,
 *     above_target_pct: ?float,
 *     status: 'open'|'on_target'|'above'|'below',
 *     hr_recovery_30s: ?int,
 *     hr_recovery_60s: ?int
 * }
 * @phpstan-type FitWorkoutExecution array{
 *     workout_name: ?string,
 *     description: ?string,
 *     planned_duration_seconds: ?float,
 *     actual_duration_seconds: float,
 *     primary_target_type: 'speed'|'heart_rate'|'power'|'cadence'|null,
 *     overall_in_target_pct: ?float,
 *     overall_below_target_pct: ?float,
 *     overall_above_target_pct: ?float,
 *     in_target_seconds: int,
 *     targeted_seconds: int,
 *     speed_alert_count: int,
 *     steps: list<FitWorkoutExecutionStep>
 * }
 */
final readonly class ActivityStreamData
{
    /**
     * @param  list<FitRecord>  $records
     * @param  list<FitSeriesPoint>  $series
     * @param  list<array{0: float, 1: float}>  $polyline
     * @param  list<FitLap>  $laps
     * @param  list<FitKmSplit>  $kmSplits
     * @param  list<FitRunWalkSegment>  $runWalkSegments
     * @param  list<FitJumpEvent>  $jumps
     * @param  array<string, mixed>  $sessionSummary
     * @param  array<string, mixed>  $sessionMetadata
     * @param  list<FitWorkoutInterval>  $workoutIntervals
     * @param  list<FitSurfaceSegment>  $surfaceSegments
     * @param  list<FitTrailSection>  $trailSections
     * @param  list<FitEvent>  $events
     * @param  list<FitDeviceInfo>  $devices
     * @param  list<FitWeatherSnapshot>  $weatherSnapshots
     * @param  array<string, mixed>  $sensorAnalytics
     * @param  array<int, float>  $powerCurve
     */
    public function __construct(
        public array $records = [],
        public array $series = [],
        public array $polyline = [],
        public array $laps = [],
        public array $kmSplits = [],
        public array $runWalkSegments = [],
        public array $jumps = [],
        public array $sessionSummary = [],
        public array $sessionMetadata = [],
        public array $workoutIntervals = [],
        public array $surfaceSegments = [],
        public array $trailSections = [],
        public array $events = [],
        public array $devices = [],
        public array $weatherSnapshots = [],
        public array $sensorAnalytics = [],
        public array $powerCurve = [],
    ) {}

    public function hasHeartRateSamples(int $minSamples = 5, int $minBpm = 30): bool
    {
        $hrCount = 0;

        foreach ($this->records as $record) {
            if (isset($record['hr']) && $record['hr'] > $minBpm) {
                $hrCount++;

                if ($hrCount >= $minSamples) {
                    return true;
                }
            }
        }

        return $hrCount >= $minSamples;
    }

    public function heartRateCoverageRatio(int $minBpm = 30): float
    {
        $total = count($this->records);

        if ($total === 0) {
            return 0.0;
        }

        $hrCount = 0;

        foreach ($this->records as $record) {
            if (isset($record['hr']) && $record['hr'] > $minBpm) {
                $hrCount++;
            }
        }

        return $hrCount / $total;
    }

    /**
     * @return array{
     *     series: list<FitSeriesPoint>,
     *     polyline: list<array{0: float, 1: float}>,
     *     laps: list<FitLap>,
     *     km_splits: list<FitKmSplit>,
     *     run_walk_segments: list<FitRunWalkSegment>,
     *     jumps: list<FitJumpEvent>,
     *     workout_intervals: list<FitWorkoutInterval>,
     *     surface_segments: list<FitSurfaceSegment>,
     *     trail_sections: list<FitTrailSection>,
     *     events: list<FitEvent>,
     *     devices: list<FitDeviceInfo>,
     *     weather_snapshots: list<FitWeatherSnapshot>,
     *     sensor_analytics: array<string, mixed>
     * }
     */
    public function toArray(): array
    {
        return [
            'series' => $this->series,
            'polyline' => $this->polyline,
            'laps' => $this->laps,
            'km_splits' => $this->kmSplits,
            'run_walk_segments' => $this->runWalkSegments,
            'jumps' => $this->jumps,
            'workout_intervals' => $this->workoutIntervals,
            'surface_segments' => $this->surfaceSegments,
            'trail_sections' => $this->trailSections,
            'events' => $this->events,
            'devices' => $this->devices,
            'weather_snapshots' => $this->weatherSnapshots,
            'sensor_analytics' => $this->sensorAnalytics,
        ];
    }
}
