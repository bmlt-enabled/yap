<?php

namespace App\Http\Controllers;

use App\Constants\CallRole;
use App\Constants\ConferenceSpecial;
use App\Constants\CycleAlgorithm;
use App\Constants\EventId;
use App\Constants\SmsDialbackOptions;
use App\Constants\SpecialPhoneNumber;
use App\Constants\TwilioCallStatus;
use App\Constants\VolunteerGender;
use App\Constants\VolunteerResponderOption;
use App\Constants\VolunteerType;
use App\Services\CallService;
use App\Services\ConferenceService;
use App\Services\ConfigService;
use App\Services\GeocodingService;
use App\Services\MeetingResultsService;
use App\Services\RefusedCallService;
use App\Services\RootServerService;
use App\Services\SettingsService;
use App\Services\TwilioService;
use App\Services\VolunteerClaimService;
use App\Services\VolunteerService;
use App\Structures\CallConfig;
use App\Structures\VolunteerRoutingParameters;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Twilio\Exceptions\TwilioException;
use Twilio\TwiML\VoiceResponse;

class HelplineController extends Controller
{
    protected ConfigService $config;
    protected VolunteerService $volunteers;
    protected SettingsService $settings;
    protected CallService $call;
    protected RootServerService $rootServer;
    protected GeocodingService $geocoding;
    protected MeetingResultsService $meetingResults;
    protected TwilioService $twilio;
    protected ConferenceService $conference;
    protected VolunteerClaimService $claims;
    protected RefusedCallService $refusedCalls;

    public function __construct(
        ConfigService    $config,
        VolunteerService $volunteers,
        SettingsService  $settings,
        CallService $call,
        RootServerService $rootServer,
        GeocodingService $geocoding,
        MeetingResultsService $meetingResults,
        TwilioService $twilio,
        ConferenceService $conference,
        VolunteerClaimService $claims,
        RefusedCallService $refusedCalls,
    ) {
        $this->config = $config;
        $this->volunteers = $volunteers;
        $this->settings = $settings;
        $this->call = $call;
        $this->rootServer = $rootServer;
        $this->geocoding = $geocoding;
        $this->meetingResults = $meetingResults;
        $this->twilio = $twilio;
        $this->conference = $conference;
        $this->claims = $claims;
        $this->refusedCalls = $refusedCalls;
    }

    public function search(Request $request)
    {
        $twiml = new VoiceResponse();
        $dial_string = "";

        if (!$request->has('ForceNumber')) {
            if (session()->has("override_service_body_id")) {
                $service_body_obj = $this->rootServer->getServiceBody($this->settings->get("service_body_id"));
            } else {
                // TODO: Address is set for the session if you are using Gender routing.  This needs to be cleaned up as some technical debt from the pre-laravel version.
                $address = session()->get('Address') ?? $this->call->getIvrResponse($request);
                $coordinates  = $this->geocoding->getCoordinatesForAddress($address);
                try {
                    if (!isset($coordinates->latitude) && !isset($coordinates->longitude)) {
                        throw new Exception("Couldn't find an address for that location.");
                    }

                    $service_body_obj = $this->meetingResults
                        ->getServiceBodyCoverage($coordinates->latitude, $coordinates->longitude);

                    if ($service_body_obj == null) {
                        if ($this->settings->has("fallback_number")) {
                            $dial_string = $this->settings->get("fallback_number");
                            $exploded_result = explode("|", $dial_string);
                            $phone_number = isset($exploded_result[0]) ? $exploded_result[0] : "";
                            $extension = isset($exploded_result[1]) ? $exploded_result[1] : "w";
                            $this->call->insertCallEventRecord(
                                EventId::HELPLINE_ROUTE,
                                (object)["helpline_number" => $phone_number, "extension" => $extension]
                            );
                            $dial = $twiml->dial();
                            $dial->number($phone_number)->setSendDigits($extension);
                            return response($twiml)->header("Content-Type", "text/xml; charset=utf-8");
                        } else {
                            throw new Exception("Couldn't find service body coverage for that location.");
                        }
                    }
                } catch (Exception $e) {
                    $twiml->redirect("input-method.php?Digits=" . $request->get("SearchType") . "&Retry=1&RetryMessage=" . urlencode($e->getMessage()))
                        ->setMethod("GET");
                    return response($twiml)->header("Content-Type", "text/xml; charset=utf-8");
                }
            }

            $location    = $service_body_obj->name;
            if (isset($service_body_obj->helpline)) {
                $dial_string = explode(":", $service_body_obj->helpline)[0];
            } else {
                $dial_string = $this->settings->has("fallback_number") ? $this->settings->get("fallback_number") : "0000000000";
            }

            $waiting_message = true;
            $captcha = false;
        } else {
            $dial_string = $request->get('ForceNumber');
            $waiting_message = isset($GLOBALS['force_dialing_notice']) || $request->has('WaitingMessage');
            $captcha = $request->has('Captcha');
            $captcha_verified = $request->has('CaptchaVerified');
        }

        $exploded_result = explode("|", $dial_string);
        $phone_number = isset($exploded_result[0]) ? $exploded_result[0] : "";
        $extension = isset($exploded_result[1]) ? $exploded_result[1] : "w";
        $service_body_id = isset($service_body_obj) ? $service_body_obj->id : 0;
        $GLOBALS['service_body_id'] = $service_body_id;

        if (!$request->has('ForceNumber')
            && (session()->has("override_service_body_id")
                || $this->rootServer->isServiceBodyHelplingCallInternallyRoutable($coordinates->latitude, $coordinates->longitude))) {
            $serviceBodyCallHandling = $this->config->getCallHandling($service_body_id);
        }

        if ($request->has('ForceNumber')) {
            $this->call->insertCallEventRecord(
                EventId::VOLUNTEER_SEARCH_FORCE_DIALED,
                (object)['number'=>$request->get('ForceNumber')]
            );
        } else if (isset($address)) {
            $this->call->insertCallEventRecord(
                EventId::VOLUNTEER_SEARCH,
                (object)['gather' => $address, 'coordinates' => isset($coordinates) ? $coordinates : null]
            );
        } else {
            $this->call->insertCallEventRecord(EventId::VOLUNTEER_SEARCH);
        }

        if ($service_body_id > 0 && isset($serviceBodyCallHandling)
            && $serviceBodyCallHandling->volunteer_routing_enabled) {
            if ($serviceBodyCallHandling->gender_routing_enabled && !session()->has('Gender')) {
                if (isset($address)) {
                    session()->put("Address", $address);
                }

                $searchType = $request->get("SearchType") ?? "-1";
                $twiml->redirect("gender-routing.php?SearchType=" . urlencode($searchType))->setMethod("GET");
                return response($twiml)->header("Content-Type", "text/xml; charset=utf-8");
            } elseif ($serviceBodyCallHandling->volunteer_routing_redirect
                && $serviceBodyCallHandling->volunteer_routing_redirect_id > 0) {
                $calculated_service_body_id = $serviceBodyCallHandling->volunteer_routing_redirect_id;
                $serviceBodyCallHandling = $this->config->getCallHandling($calculated_service_body_id);
            } else {
                $calculated_service_body_id = $service_body_id;
            }

            if ($this->settings->get("announce_servicebody_volunteer_routing")) {
                $twiml->say(
                    sprintf(
                        "%s... %s %s",
                        $this->settings->word('please_stand_by'),
                        $this->settings->word('relocating_your_call_to'),
                        $location
                    )
                )
                    ->setVoice($this->settings->voice())
                    ->setLanguage($this->settings->get('language'));
            } else {
                $twiml->say($this->settings->word('please_wait_while_we_connect_your_call'))
                    ->setVoice($this->settings->voice())
                    ->setLanguage($this->settings->get('language'));
            }

            $dial = $twiml->dial();
            $dial->conference($this->conference->getConferenceName($calculated_service_body_id))
                ->setWaitUrl($serviceBodyCallHandling->moh_count == 1 ? $serviceBodyCallHandling->moh : "playlist.php?items=" . $serviceBodyCallHandling->moh)
                ->setStatusCallback("helpline-dialer.php?service_body_id=" . $calculated_service_body_id . "&Caller=" . $request->get('Called') . $this->settings->getSessionLink())
                ->setStartConferenceOnEnter("false")
                ->setEndConferenceOnExit("true")
                ->setStatusCallbackMethod("GET")
                ->setStatusCallbackEvent("start join end leave")
                ->setWaitMethod("GET")
                ->setBeep("false");
        } elseif ($phone_number != "") {
            if (!$request->has("ForceNumber")) {
                $twiml->say(
                    $this->settings->word('please_stand_by') . "... " . $this->settings->word('relocating_your_call_to') . "... " . $location
                )
                    ->setVoice($this->settings->voice())
                    ->setLanguage($this->settings->get('language'));
            } elseif ($request->has("ForceNumber")) {
                if ($captcha) {
                    $gather = $twiml->gather()
                        ->setLanguage($this->settings->get('gather_language'))
                        ->setHints($this->settings->get('gather_hints'))
                        ->setInput("dtmf")
                        ->setTimeout(15)
                        ->setNumDigits(1)
                        ->setAction(("helpline-search.php?CaptchaVerified=1&ForceNumber="
                        . urlencode($request->get('ForceNumber'))
                        . ($this->settings->getSessionLink())
                        . ($waiting_message ? "&WaitingMessage=1" : "")));

                    $gather->say($this->settings->get('title') .  "..." . $this->settings->word('press_any_key_to_continue'))
                        ->setVoice($this->settings->voice())
                        ->setLanguage($this->settings->get('language'));
                    $twiml->hangup();
                } elseif ($waiting_message) {
                    $twiml->say(!$captcha_verified ? $this->settings->get('title') : ""
                        .  $this->settings->word('please_wait_while_we_connect_your_call'))
                        ->setVoice($this->settings->voice())
                        ->setLanguage($this->settings->get('language'));
                }
            }
            $this->call->insertCallEventRecord(
                EventId::HELPLINE_ROUTE,
                (object)["helpline_number" => $phone_number, "extension" => $extension]
            );
            $dial = $twiml->dial();
            $dial->number($phone_number)
                ->setSendDigits($extension);
        } else {
            $twiml->redirect("input-method.php?Digits="
                . urlencode($request->get("SearchType"))
                . "&Retry=1&RetryMessage="
                . urlencode($this->settings->word('the_location_you_entered_is_not_found')))
                ->setMethod("GET");
        }

        return response($twiml)->header("Content-Type", "text/xml; charset=utf-8");
    }

    public function dial(Request $request)
    {
        if ($request->has('noop')) {
            // A blasted volunteer leg ended: that volunteer is free again (#540).
            if ($request->has('service_body_id')) {
                $this->releaseEndedLeg($request, $request->get('service_body_id'));
            }

            if ($request->has('CallStatus') &&
                ($request->get('CallStatus') == TwilioCallStatus::NOANSWER
                    || $request->get('CallStatus') == TwilioCallStatus::FAILED
                    || $request->get('CallStatus') == TwilioCallStatus::BUSY)) {
                $this->countNoAnswer($request);
            }

            return response([])->header("Content-Type", "application/json");
        }

        Log::debug("Triggering volunteer call: CallSid={$request->get('CallSid')} SequenceNumber={$request->get('SequenceNumber')} CallStatus={$request->get('CallStatus')}");

        $serviceBodyCallHandling = $this->config->getCallHandling($this->settings->get('service_body_id'));

        // A volunteer leg ended: that volunteer is free again, before the next
        // one is chosen, so a strategy that loops can come back to them (#540).
        $this->releaseEndedLeg($request, $serviceBodyCallHandling->service_body_id);

        if ($request->has('Debug') && intval($request->get('Debug')) == 1) {
            return response()
                ->json($this->getCallConfig($request, $serviceBodyCallHandling))
                ->header("Content-Type", "application/json");
        }

        // Only volunteer-progression and participant-leave consume $conferences.
        // Post-call cleanup callbacks (empty CallStatus, SequenceNumber 2/3) never
        // match those branches, and their conference has already ended, so the
        // lookup would exhaust every retry and hold a PHP worker for no reason.
        $needsConference = ($request->has('SequenceNumber') && intval($request->get('SequenceNumber')) == 1)
            || ($request->has('CallStatus') &&
                ($request->get('CallStatus') == TwilioCallStatus::NOANSWER
                    || $request->get('CallStatus') == TwilioCallStatus::COMPLETED
                    || $request->get('CallStatus') == TwilioCallStatus::FAILED
                    || $request->get('CallStatus') == TwilioCallStatus::BUSY))
            || ($request->has('StatusCallbackEvent') && $request->get('StatusCallbackEvent') == 'participant-leave');

        if (!$needsConference) {
            return response([])->header("Content-Type", "application/json");
        }

        // Sometime in August 2023, Twilio introduced a change in API Behavior. The conferences API
        // now seems to be eventually consistent. Sometimes we get the conference back on the first
        // try, and other times it takes a few tries. Retrying every half second seems to get the
        // job done after no more than about 4 retries in the worst case. We try up to 8 times just
        // to be safe. PHP's sleep() truncates floats (sleep(0.5) is sleep(0)), so the delay is in
        // microseconds. Transient list errors are treated like an empty result so they are retried
        // and cannot 500 the webhook mid-call.
        $conferences = [];
        for ($i = 0; $i < ConferenceSpecial::EVENTUAL_CONSISTENCY_RETRIES; $i++) {
            try {
                $conferences = $this->twilio->client()
                    ->conferences
                    ->read(array("friendlyName" => $request->get('FriendlyName'), "status" => "in-progress"));
            } catch (TwilioException $e) {
                Log::warning("conferences list failed, retry $i: " . $e->getMessage());
                $conferences = [];
            }

            if ($i > 0) {
                Log::debug("conferences eventual consistency issue, retry $i");
            }

            if (count($conferences) > 0) {
                break;
            }

            if ($i < ConferenceSpecial::EVENTUAL_CONSISTENCY_RETRIES - 1) {
                Sleep::usleep(ConferenceSpecial::EVENTUAL_CONSISTENCY_RETRY_DELAY_MICROSECONDS);
            }
        }

        // The conference's first callback starts the dialer, and a volunteer
        // leg's final status moves it on. If Twilio delivers one again, acting
        // on it again would dial and text volunteers twice (#1331).
        $callback = null;
        if (count($conferences) > 0) {
            $callback = $request->has('SequenceNumber') && intval($request->get('SequenceNumber')) == 1
                ? VolunteerClaimService::conferenceStarted($conferences[0]->sid)
                : $this->finishedLeg($request);
        }
        if ($callback === null) {
            return $this->conferenceCallback($request, $serviceBodyCallHandling, $conferences);
        }

        $serviceBodyId = $serviceBodyCallHandling->service_body_id;
        if (!$this->claims->actOnce($serviceBodyId, $callback)) {
            Log::info("Ignoring a repeated callback for conference {$request->get('FriendlyName')} ({$callback})");
            return response([])->header("Content-Type", "application/json");
        }

        $reachedOut = false;
        try {
            return $this->conferenceCallback($request, $serviceBodyCallHandling, $conferences, $reachedOut);
        } finally {
            // Nobody was dialed or texted, so a repeat of the callback may try again.
            if (!$reachedOut) {
                $this->claims->notActedOn($serviceBodyId, $callback);
            }
        }
    }

    /** The name actOnce() knows this request by if it is a volunteer leg's final status, or null. */
    private function finishedLeg(Request $request): ?string
    {
        $callSid = $request->get('CallSid');
        if ($request->has('StatusCallbackEvent') || !is_string($callSid) || $callSid === ''
            || !in_array($request->get('CallStatus'), VolunteerClaimService::FINAL_STATUSES, true)) {
            return null;
        }

        return VolunteerClaimService::legFinished($callSid);
    }

    /**
     * Count a blasted leg nobody answered, once: counted twice, it would send
     * the caller to voicemail while another volunteer's phone still rings.
     */
    private function countNoAnswer(Request $request): void
    {
        $serviceBodyId = $request->get('service_body_id');
        $callback = $serviceBodyId === null ? null : $this->finishedLeg($request);
        if ($callback !== null && !$this->claims->actOnce($serviceBodyId, $callback)) {
            Log::info("Ignoring a repeated callback for a blasted volunteer ({$callback})");
            return;
        }

        try {
            $this->twilio->incrementNoAnswerCount();
        } catch (\Throwable $e) {
            if ($callback !== null) {
                $this->claims->notActedOn($serviceBodyId, $callback);
            }
            throw $e;
        }
    }

    /**
     * Act on a callback for the caller's conference: dial the next volunteer
     * (or send the caller to voicemail), or clean up after someone who left.
     * $reachedOut is set once yap is about to dial, text or redirect anyone.
     */
    private function conferenceCallback(Request $request, $serviceBodyCallHandling, array $conferences, bool &$reachedOut = false)
    {
        if (count($conferences) > 0) {
            if ($request->has('StatusCallbackEvent') && $request->get('StatusCallbackEvent') == 'participant-join' &&
                ($request->has('SequenceNumber') && intval($request->get('SequenceNumber')) == 1 )) {
                $this->call->setConferenceParticipant(
                    $request->get('FriendlyName'),
                    $request->get('CallSid'),
                    CallRole::CALLER
                );
                $this->call->insertCallEventRecord(EventId::CALLER_IN_CONFERENCE);
            }

            // TODO: Make timeout configurable per volunteer
            if (( $request->has('SequenceNumber') && intval($request->get('SequenceNumber')) == 1 ) ||
                ( $request->has('CallStatus') &&
                    ($request->get('CallStatus') == TwilioCallStatus::NOANSWER
                        || $request->get('CallStatus') == TwilioCallStatus::COMPLETED
                        || $request->get('CallStatus') == TwilioCallStatus::FAILED
                        || $request->get('CallStatus') == TwilioCallStatus::BUSY ))) {
                $inProgress = null;
                $callConfig = $this->getCallConfig($request, $serviceBodyCallHandling, claim: true, inProgress: $inProgress);
                // Claimed while choosing; any not dialed after all are released
                // in the finally below, also when something fails before dialing.
                $notDialed = VolunteerClaimService::numbersToDial($callConfig->volunteer);
                try {
                    if ($request->has('CallStatus') && $request->get('CallStatus') == TwilioCallStatus::NOANSWER) {
                        $this->call->insertCallEventRecord(EventId::VOLUNTEER_NOANSWER, (object)['to_number' => $request->get('Called')]);
                        $this->call->setConferenceParticipant(
                            $request->get('FriendlyName'),
                            $request->get('CallSid'),
                            CallRole::VOLUNTEER
                        );
                    } else if ($request->has('CallStatus') && $request->get('CallStatus') == TwilioCallStatus::FAILED) {
                        Log::error(sprintf("Volunteer Call Failed %s: %s", $request->get('Called'), $request->get('ErrorMessage')));
                        $this->call->insertCallEventRecord(EventId::VOLUNTEER_NUMBER_BAD, (object)['to_number' => $request->get('Called'), 'error' => $request->get('ErrorMessage')]);
                        $this->call->setConferenceParticipant(
                            $request->get('FriendlyName'),
                            $request->get('CallSid'),
                            CallRole::VOLUNTEER
                        );
                    } else if ($request->has('CallStatus') && $request->get('CallStatus') == TwilioCallStatus::BUSY) {
                        Log::error(sprintf("Volunteer Call Busy %s: %s", $request->get('Called'), $request->get('ErrorMessage')));
                        $this->call->insertCallEventRecord(EventId::VOLUNTEER_NUMBER_BUSY, (object)['to_number' => $request->get('Called')]);
                        $this->call->setConferenceParticipant(
                            $request->get('FriendlyName'),
                            $request->get('CallSid'),
                            CallRole::VOLUNTEER
                        );
                    }

                    Log::debug("Next volunteer to call " . $callConfig->volunteer->phoneNumber);
                    $participants = $this->twilio->client()->conferences($conferences[0]->sid)->participants->read();

                    // Do not call if the caller hung up.
                    if (count($participants) == 1) {
                        try {
                            $callerSid = $participants[0]->callSid;
                            session()->put('master_callersid', $callerSid);
                            $callerNumber = $this->twilio->client()->calls($callerSid)->fetch()->from;
                            if (strpos($callerNumber, "+") !== 0) {
                                $callerNumber .= "+" . trim($callerNumber);
                            }
                            Log::debug("callerNumber: " . $callerNumber . ", callerSid: " . $callerSid);
                            $reachedOut = true;
                            // Twilio can refuse a call outright (#1276). No leg exists then, so no
                            // status callback will ever move this caller on: do it here, until a
                            // volunteer's phone rings or there is only voicemail left.
                            $refused = [];
                            while (true) {
                                if ($callConfig->volunteer->phoneNumber == SpecialPhoneNumber::VOICE_MAIL || $callConfig->volunteer->phoneNumber == SpecialPhoneNumber::UNKNOWN) {
                                    Log::debug("Calling voicemail.");
                                    $this->twilio->sendToVoicemail($callerSid, $callConfig->voicemail_url . "&caller_number=" . $callerNumber);
                                    break;
                                }

                                if ($this->dialVolunteers($callConfig, $serviceBodyCallHandling, $callerSid, $callerNumber, $notDialed) > 0) {
                                    break;
                                }

                                $this->claims->release($serviceBodyCallHandling->service_body_id, array_values($notDialed), $callConfig->dial_id);
                                $refused = array_merge($refused, array_values($notDialed), [$callConfig->volunteer->phoneNumber]);
                                $notDialed = [];
                                $callConfig = $this->getCallConfig(
                                    $request,
                                    $serviceBodyCallHandling,
                                    claim: true,
                                    refused: $refused,
                                    tracker: $callConfig->volunteer_routing_params->tracker + 1,
                                    inProgress: $inProgress,
                                );
                                $notDialed = VolunteerClaimService::numbersToDial($callConfig->volunteer);
                            }
                        } catch (TwilioException $e) {
                            Log::critical($e);
                        }
                    }
                } finally {
                    $this->claims->release($serviceBodyCallHandling->service_body_id, array_values($notDialed), $callConfig->dial_id);
                }
            } elseif ($request->has('StatusCallbackEvent') && $request->get('StatusCallbackEvent') == 'participant-leave') {
                $conference_sid = $conferences[0]->sid;
                $conference_participants = $this->twilio->client()->conferences($conference_sid)->participants;
                foreach ($conference_participants as $participant) {
                    try {
                        Log::debug("Someone left the conference: " . $participant->callSid);
                        $this->twilio->client()->calls($participant->callSid)->update(array( 'status' => TwilioCallStatus::COMPLETED ));
                    } catch (TwilioException $e) {
                        Log::critical($e);
                    }
                }
            }
        } elseif ($request->has('StatusCallbackEvent') && $request->get('StatusCallbackEvent') == 'participant-leave') {
            $participant = $this->call->getConferenceParticipant($request->get('CallSid'));
            if ($participant->role == CallRole::CALLER) {
                $this->call->insertCallEventRecord(EventId::CALLER_HUP);
            } elseif ($participant->role == CallRole::VOLUNTEER) {
                $this->call->insertCallEventRecord(EventId::VOLUNTEER_HUP);
            }
        }

        return response([])->header("Content-Type", "application/json");
    }

    /**
     * Ring every number of $callConfig's volunteer (several when blasting).
     * One Twilio refuses is recorded like a failed call, raises an alert, and
     * does not keep the others from ringing (#1276).
     *
     * @param list<string> $notDialed the numbers to ring; each one that rings is taken out
     * @return int how many phones ring
     */
    private function dialVolunteers($callConfig, $serviceBodyCallHandling, $callerSid, $callerNumber, array &$notDialed): int
    {
        $dialed = [];
        foreach ($notDialed as $index => $volunteer_number) {
            if ($serviceBodyCallHandling->volunteer_sms_notification_enabled) {
                Log::debug("Sending volunteer SMS notification: " . $volunteer_number);
                $dialbackString = $this->call->getDialbackString($callerSid, $callConfig->options['callerId'], SmsDialbackOptions::VOLUNTEER_NOTIFICATION);
                try {
                    $this->twilio->client()->messages->create(
                        $volunteer_number,
                        array(
                            "body" => sprintf(
                                "%s %s. %s",
                                $this->settings->word('you_have_an_incoming_phoneline_call_from') . " ",
                                $callerNumber,
                                $dialbackString
                            ),
                            "from" => $callConfig->options['callerId']
                        )
                    );
                } catch (TwilioException $e) {
                    // The text only announces the call, which can still go through.
                    Log::error("Could not text volunteer {$volunteer_number} about the call: " . $e->getMessage());
                }
            }

            Log::debug("Calling: " . $volunteer_number);
            $this->call->insertCallEventRecord(EventId::VOLUNTEER_DIALED, (object)['to_number' => $volunteer_number]);
            try {
                $this->twilio->client()->calls->create(
                    $volunteer_number,
                    $callConfig->options['callerId'],
                    $callConfig->options
                );
                $dialed[] = $volunteer_number;
                unset($notDialed[$index]);
            } catch (TwilioException $e) {
                Log::critical("Twilio refused the call to volunteer {$volunteer_number}: {$e->getCode()} {$e->getMessage()}");
                $this->call->insertCallEventRecord(
                    EventId::VOLUNTEER_NUMBER_BAD,
                    (object)['to_number' => $volunteer_number, 'error' => $e->getMessage(), 'code' => $e->getCode()]
                );
                $this->refusedCalls->refused($volunteer_number, $e);
            }
        }
        $this->refusedCalls->accepted($dialed);

        if ($serviceBodyCallHandling->call_strategy == CycleAlgorithm::BLASTING) {
            // Only the phones that ring report back: voicemail waits for those alone.
            session()->put('no_answer_max', count($dialed));
        }

        return count($dialed);
    }

    private function getWebhookUrl(Request $request)
    {
        $voice_url = str_replace("/endpoints", "", "https://".$request->server('HTTP_HOST').$request->server('PHP_SELF'));
        if (strpos(basename($voice_url), ".php")) {
            return substr($voice_url, 0, strrpos($voice_url, "/"));
        } elseif (strpos($voice_url, "?")) {
            return substr($voice_url, 0, strrpos($voice_url, "?"));
        } else {
            return $voice_url;
        }
    }

    /**
     * If $request is a volunteer leg's status callback with a final status,
     * release yap's claim on that volunteer (#540). The leg was placed from
     * the helpline's number, so that is the country a volunteer typed in
     * national format was dialed in.
     */
    private function releaseEndedLeg(Request $request, $serviceBodyId): void
    {
        if ($request->has('StatusCallbackEvent')
            || !in_array($request->get('CallStatus'), VolunteerClaimService::FINAL_STATUSES, true)) {
            return;
        }

        $dialId = $request->get('dial_id');
        $this->claims->legEnded(
            $serviceBodyId,
            $request->get('To') ?? $request->get('Called'),
            array_filter([$request->get('From'), $request->get('Caller')], 'is_string'),
            is_string($dialId) && $dialId !== '' ? $dialId : null,
        );
    }

    /**
     * With $claim, the volunteer is chosen under the service body's lock and
     * claimed before the lock is let go, so a call choosing at the same moment
     * sees them as taken (#540). The claim is made as dial $config->dial_id,
     * which the legs' status callback carries back. The caller must dial them,
     * or release the claim.
     *
     * After Twilio refused a call (#1276), $refused holds the numbers it
     * refused for this caller and $tracker where to carry on. $inProgress
     * keeps Twilio's list of calls, so a request asks for it only once.
     */
    private function getCallConfig(
        $request,
        $serviceBodyCallHandling,
        bool $claim = false,
        array $refused = [],
        ?int $tracker = null,
        ?array &$inProgress = null,
    ) {
        $tracker ??= !$request->has("tracker") ? 0 : $request->get("tracker");

        $caller_id = $this->call->getOutboundDialingCallerId($serviceBodyCallHandling);

        if ($request->has("OriginalCallerId")) {
            $original_caller_id = $request->get("OriginalCallerId");
        } elseif ($request->has("Caller")) {
            $original_caller_id = $request->get("Caller");
        } else {
            $original_caller_id = SpecialPhoneNumber::UNKNOWN;
        }

        $config = new CallConfig();
        $volunteer_routing_parameters = new VolunteerRoutingParameters();
        $volunteer_routing_parameters->service_body_id = $serviceBodyCallHandling->service_body_id;
        $volunteer_routing_parameters->tracker = $tracker;
        $volunteer_routing_parameters->cycle_algorithm = $serviceBodyCallHandling->call_strategy;
        $volunteer_routing_parameters->volunteer_type = VolunteerType::PHONE;
        $volunteer_routing_parameters->volunteer_gender = session()->get('Gender') ?? VolunteerGender::UNSPECIFIED;
        $volunteer_routing_parameters->volunteer_responder = VolunteerResponderOption::UNSPECIFIED;
        $volunteer_routing_parameters->volunteer_language = $this->settings->get('language');
        $volunteer_routing_parameters->dialed_from = is_string($caller_id) ? $caller_id : null;
        session()->put("volunteer_routing_parameters", $volunteer_routing_parameters);
        $config->volunteer_routing_params = $volunteer_routing_parameters;
        // Skip volunteers already on one of yap's calls (#1738), or that another
        // call has just dialed and who have not answered yet (#540). This may
        // move the tracker past them, so the next step reads it back from the params.
        $serviceBodyId = $serviceBodyCallHandling->service_body_id;
        $choose = fn () => $this->volunteers->getHelplineVolunteer(
            $config->volunteer_routing_params,
            function () use ($serviceBodyId, &$inProgress) {
                $busy = $inProgress ??= $this->twilio->busyNumbers();
                foreach ($this->claims->claimedNumbers($serviceBodyId) as $number => $otherEnds) {
                    $busy[$number] ??= $otherEnds;
                }

                return $busy;
            },
            $refused
        );
        $dialId = $claim ? VolunteerClaimService::newDialId() : null;
        $volunteer = !$claim ? $choose() : $this->claims->whileChoosing($serviceBodyId, function (bool $locked) use ($choose, $serviceBodyId, $serviceBodyCallHandling, $dialId) {
            $volunteer = $choose();
            if (!$locked) {
                // Fail open: dial as before #540, without claiming.
                return $volunteer;
            }
            $this->claims->claim(
                $serviceBodyId,
                VolunteerClaimService::numbersToDial($volunteer),
                intval($serviceBodyCallHandling->call_timeout),
                $dialId
            );

            return $volunteer;
        });
        $tracker = $config->volunteer_routing_params->tracker;
        $config->volunteer = $volunteer;
        $config->dial_id = $dialId;
        $dialIdParam = $dialId === null ? '' : '&dial_id=' . $dialId;
        $config->options = array(
            'method' => 'GET',
            'url'  => ($this->getWebhookUrl($request) . '/helpline-outdial-response.php?conference_name='
                . $request->get('FriendlyName') . '&service_body_id='
                . $serviceBodyCallHandling->service_body_id . $this->settings->getSessionLink() . $dialIdParam),
            'statusCallback'       => $serviceBodyCallHandling->call_strategy == CycleAlgorithm::BLASTING
                ? ($this->getWebhookUrl($request) . '/helpline-dialer.php?noop=1&service_body_id=' . $serviceBodyCallHandling->service_body_id
                    . $this->settings->getSessionLink() . $dialIdParam)
                : ($this->getWebhookUrl($request) . '/helpline-dialer.php?service_body_id=' . $serviceBodyCallHandling->service_body_id
                    . ('&tracker=' . ++$tracker)
                    . ('&FriendlyName=' . $request->get('FriendlyName')
                    . ('&OriginalCallerId=' . trim($original_caller_id))
                    . ($this->settings->getSessionLink()) . $dialIdParam)),
            'statusCallbackEvent'  => 'completed',
            'statusCallbackMethod' => 'GET',
            'timeout'              => $serviceBodyCallHandling->call_timeout,
            'callerId'             => $caller_id,
            'originalCallerId'     => $original_caller_id
        );

        $callToken = $this->call->getCallTokenForForwarding($serviceBodyCallHandling);
        if ($callToken !== null) {
            $config->options['callToken'] = $callToken;
        }

        $config->voicemail_url = $this->getWebhookUrl($request) . '/voicemail.php?service_body_id='
            . $serviceBodyCallHandling->service_body_id . '&caller_id='
            . trim($config->options['callerId']) . $this->settings->getSessionLink();
        if (!session()->has('ActiveVolunteer')) {
            session()->put('ActiveVolunteer', $volunteer);
        }

        if ($serviceBodyCallHandling->call_strategy == CycleAlgorithm::BLASTING) {
            session()->put('no_answer_max', count(explode(",", $config->volunteer->phoneNumber)));
            session()->put('voicemail_url', $config->voicemail_url);
        } else {
            session()->put('no_answer_max', 0);
        }

        return $config;
    }
}
