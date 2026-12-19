<?php

use App\Constants\CycleAlgorithm;
use App\Constants\SpecialPhoneNumber;
use App\Constants\VolunteerGender;
use App\Constants\VolunteerResponderOption;
use App\Constants\VolunteerType;
use App\Models\ConfigData;
use App\Services\VolunteerService;
use App\Structures\VolunteerData;
use App\Structures\VolunteerRoutingParameters;
use Illuminate\Support\Carbon;

/**
 * Regression coverage for https://github.com/bmlt-enabled/yap/issues/1717.
 *
 * The admin's 24/7 button saves 12:00 AM to 11:59 PM for every day, which used
 * to leave nobody on shift from 23:59:00 to midnight. 2026-12-18 is a Friday
 * (day 6).
 */

const SHIFT_TZ = "America/New_York";
const SHIFT_SERVICE_BODY = 4400;
const SHIFT_VOLUNTEER_NUMBER = "(555) 111-0001";

function boundaryShift(int $day, string $startTime, string $endTime): array
{
    return ["day" => $day, "tz" => SHIFT_TZ, "start_time" => $startTime, "end_time" => $endTime];
}

/** The number routed to at $time (in SHIFT_TZ) for one volunteer with these shifts. */
function numberRoutedAt(string $time, array $shifts, int $strategy = CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL): string
{
    $volunteer = new VolunteerData();
    $volunteer->volunteer_name = "Corey";
    $volunteer->volunteer_phone_number = SHIFT_VOLUNTEER_NUMBER;
    $volunteer->volunteer_gender = VolunteerGender::UNSPECIFIED;
    $volunteer->volunteer_responder = VolunteerResponderOption::UNSPECIFIED;
    $volunteer->volunteer_enabled = true;
    $volunteer->volunteer_shift_schedule = base64_encode(json_encode($shifts));
    ConfigData::createVolunteer(SHIFT_SERVICE_BODY, 43, $volunteer);

    test()->travelTo(Carbon::parse($time, SHIFT_TZ));

    $params = new VolunteerRoutingParameters();
    $params->service_body_id = SHIFT_SERVICE_BODY;
    $params->tracker = 0;
    $params->cycle_algorithm = $strategy;
    $params->volunteer_type = VolunteerType::PHONE;
    $params->volunteer_gender = VolunteerGender::UNSPECIFIED;
    $params->volunteer_responder = VolunteerResponderOption::UNSPECIFIED;
    $params->volunteer_language = "en-US";

    return app(VolunteerService::class)->getHelplineVolunteer($params)->phoneNumber;
}

beforeEach(function () {
    $_SESSION = [];
});

test('a 24/7 volunteer is on shift across midnight', function (int $strategy, string $time) {
    $allWeek = array_map(fn (int $day) => boundaryShift($day, "12:00 AM", "11:59 PM"), range(1, 7));

    expect(numberRoutedAt($time, $allWeek, $strategy))->toBe(SHIFT_VOLUNTEER_NUMBER);
})->with([
    'linear loop forever' => [CycleAlgorithm::LINEAR_LOOP_FOREVER],
    'linear cycle and voicemail' => [CycleAlgorithm::LINEAR_CYCLE_AND_VOICEMAIL],
    'random loop forever' => [CycleAlgorithm::RANDOM_LOOP_FOREVER],
    'blasting' => [CycleAlgorithm::BLASTING],
    'random cycle and voicemail' => [CycleAlgorithm::RANDOM_CYCLE_AND_VOICEMAIL],
])->with([
    '23:59:00' => ['2026-12-18 23:59:00'],
    '23:59:30' => ['2026-12-18 23:59:30'],
    'the last microsecond of the day' => ['2026-12-18 23:59:59.999999'],
    'midnight' => ['2026-12-19 00:00:00'],
]);

test('a shift ends when it should', function (string $endTime, string $time, string $expectedNumber) {
    expect(numberRoutedAt($time, [boundaryShift(6, "09:00 AM", $endTime)]))->toBe($expectedNumber);
})->with([
    '11:59 PM, at 23:59:30' => ['11:59 PM', '2026-12-18 23:59:30', SHIFT_VOLUNTEER_NUMBER],
    '11:59 PM, at midnight' => ['11:59 PM', '2026-12-19 00:00:00', SpecialPhoneNumber::UNKNOWN],
    '11:58 PM, at 23:58:01' => ['11:58 PM', '2026-12-18 23:58:01', SpecialPhoneNumber::UNKNOWN],
    '5 PM, at 17:00:00' => ['05:00 PM', '2026-12-18 17:00:00', SHIFT_VOLUNTEER_NUMBER],
    '5 PM, at 17:00:01' => ['05:00 PM', '2026-12-18 17:00:01', SpecialPhoneNumber::UNKNOWN],
]);

test('an overnight volunteer has no gap at midnight', function (string $time, string $expectedNumber) {
    // A shift is a single day, so 10 PM to 6 AM is saved as two.
    $overnight = [boundaryShift(6, "10:00 PM", "11:59 PM"), boundaryShift(7, "12:00 AM", "06:00 AM")];

    expect(numberRoutedAt($time, $overnight))->toBe($expectedNumber);
})->with([
    'before the shift' => ['2026-12-18 21:59:59', SpecialPhoneNumber::UNKNOWN],
    'the last minute of Friday' => ['2026-12-18 23:59:30', SHIFT_VOLUNTEER_NUMBER],
    'Saturday midnight' => ['2026-12-19 00:00:00', SHIFT_VOLUNTEER_NUMBER],
    'after the shift' => ['2026-12-19 06:00:01', SpecialPhoneNumber::UNKNOWN],
]);
