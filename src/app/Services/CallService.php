<?php

namespace App\Services;

use App\Constants\SearchType;
use App\Constants\SpecialPhoneNumber;
use App\Http\Controllers\MediaController;
use App\Models\Alert;
use App\Repositories\ReportsRepository;
use App\Repositories\VoicemailRepository;
use App\Structures\RecordType;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;
use Twilio\Exceptions\TwilioException;

class CallService extends Service
{
    protected ReportsRepository $reports;
    protected VoicemailRepository $voicemail;
    protected TwilioService $twilio;

    public function __construct(
        ReportsRepository $reports,
        TwilioService $twilio,
        VoicemailRepository $voicemail,
    ) {
        parent::__construct(App::make(SettingsService::class));
        $this->reports = $reports;
        $this->twilio = $twilio;
        $this->voicemail = $voicemail;
    }

    public function getVoicemail()
    {
        return $this->voicemail;
    }

    public function getIvrResponse($request, $expected_exacts = array(), $expected_likes = array(), $field = 'Digits')
    {
        $response = "0";

        if ($request->has($field)) {
            $response = $request->get($field);
        } elseif ($request->has('SpeechResult')) {
            $response = intval($request->get('SpeechResult'));
        }

        if (count($expected_exacts) > 0 || count($expected_likes) > 0) {
            $found_at_least_once = false;
            foreach ($expected_exacts as $expected_exact) {
                if ($expected_exact === intval($response)) {
                    $found_at_least_once = true;
                }
            }

            if (!$found_at_least_once) {
                foreach ($expected_likes as $expected_like) {
                    if (str_contains($response, $expected_like)) {
                        $found_at_least_once = true;
                    }
                }
            }

            if (!$found_at_least_once) {
                return null;
            }
        }

        return $response;
    }

    public function insertCallEventRecord($eventId, $meta = null): void
    {
        if (request()->has('CallSid')) {
            $callSid = request()->get('CallSid');
            $type = RecordType::PHONE;
        } elseif (request()->has('SmsSid')) {
            $callSid = request()->get('SmsSid');
            $type = RecordType::SMS;
        } else {
            return;
        }

        $metaAsJson = isset($meta) ? json_encode($meta) : null;
        $serviceBodyId = $this->settings->get('service_body_id');
        date_default_timezone_set('UTC');
        $this->reports->insertCallEventRecord($callSid, $eventId, $serviceBodyId, $metaAsJson, $type);
    }

    public function insertCallRecord($callRecord): void
    {
        date_default_timezone_set('UTC');
        $this->reports->insertCallRecord($callRecord);
    }

    public function createMisconfiguredPhoneNumberAlert(string $phoneNumber): void
    {
        Alert::createMisconfiguredPhoneNumberAlert($phoneNumber);
    }

    public function setConferenceParticipant($friendlyname, $callsid, $role): void
    {
        try {
            $conferences = $this->twilio->client()->conferences->read(array ("friendlyName" => $friendlyname, "status" => "in-progress"));
        } catch (TwilioException $e) {
            Log::critical($e);
            return;
        }
        if (count($conferences) == 0) {
            // The conference ends as soon as the caller hangs up, so there is nothing left to record against.
            Log::debug(sprintf("No in-progress conference found for %s, not recording participant %s.", $friendlyname, $callsid));
            return;
        }
        $this->reports->setConferenceParticipant($friendlyname, $conferences[0]->sid, $callsid, $role);
    }

    public function getConferenceParticipant($callsid)
    {
        return $this->reports->getConferenceParticipant($callsid);
    }

    public function getOutboundDialingCallerId($serviceBodyCallHandling)
    {
        if ($serviceBodyCallHandling->forced_caller_id_enabled) {
            return $serviceBodyCallHandling->forced_caller_id_number;
        } else if (request()->has("Caller")) {
            return request()->get("Caller");
        } else if (request()->has("caller_id")) {
            return request()->get("caller_id");
        } else {
            return SpecialPhoneNumber::UNKNOWN;
        }
    }

    public function getCallTokenForForwarding($serviceBodyCallHandling): ?string
    {
        if ($serviceBodyCallHandling->forced_caller_id_enabled) {
            return null;
        }

        return session()->get('call_token');
    }

    public function getVoicemailMessageHtml($callerSid, $callerId, $smsDialbackOptions, $serviceBodyName, $callerNumber, $recordingUrl) : string
    {
        $dialbackString = $this->getDialbackString($callerSid, $callerId, $smsDialbackOptions);
        return sprintf(
            "<!DOCTYPE html><html><head><meta http-equiv=\"content-type\" content=\"text/html; charset=UTF-8\"></head><body text=\"#000000\" bgcolor=\"#FFFFFF\"><p></p><h2> %s %s %s %s %s.<br> %s: <a href=\"%s\">%s</a></h2></body></html> %s",
            $this->settings->word('you_have_a_message_from_the'),
            $serviceBodyName,
            strtolower($this->settings->word('helpline')),
            $this->settings->word('from_the_caller'),
            $callerNumber,
            $this->settings->word('voicemail'),
            htmlspecialchars($this->recordingLink($recordingUrl), ENT_QUOTES),
            $this->settings->word('listen_to_message'),
            $dialbackString
        );
    }

    public function getVoicemailMessage($callerSid, $callerId, $smsDialbackOptions, $serviceBodyName, $callerNumber, $recordingUrl) : string
    {
        $dialbackString = $this->getDialbackString($callerSid, $callerId, $smsDialbackOptions);
        return sprintf(
            "%s %s %s %s %s. %s: %s. %s",
            $this->settings->word('you_have_a_message_from_the'),
            $serviceBodyName,
            strtolower($this->settings->word('helpline')),
            $this->settings->word('from_the_caller'),
            $callerNumber,
            $this->settings->word('voicemail'),
            $this->recordingLink($recordingUrl),
            $dialbackString
        );
    }

    private function recordingLink($recordingUrl): string
    {
        return MediaController::proxyUrl(
            $recordingUrl,
            App::make(RecordingCredentialsService::class)->sourceOfCurrentCall()
        );
    }

    public function getDialbackString($callsid, $dialbackNumber, $option)
    {
        $dialback_string = "";
        # Bitwise detection
        if ($this->settings->get('sms_dialback_options') & $option) {
            $pin_lookup = $this->reports->lookupPinForCallSid($callsid);
            if (count($pin_lookup) > 0) {
                $dialback_digit_map_digit = $this->getOptionForSearchType(SearchType::DIALBACK);
                if ($this->settings->has('language_selections')) {
                    $language_selections = $this->settings->get('language_selections');
                    $language = $this->settings->get('language');
                    $language_selections_array = explode(",", $language_selections);
                    $language_index = array_search($language, $language_selections_array);
                    $language_digit = $language_index + 1;

                    $dialback_string = sprintf(
                        "%s: %s,,,%s,,,%s,,,%s#.  PIN: %s",
                        $this->settings->word('tap_to_dialback'),
                        $dialbackNumber,
                        $language_digit,
                        $dialback_digit_map_digit,
                        $pin_lookup[0]->pin,
                        $pin_lookup[0]->pin
                    );
                } else {
                    $dialback_string = sprintf(
                        "%s: %s,,,%s,,,%s#.  PIN: %s",
                        $this->settings->word('tap_to_dialback'),
                        $dialbackNumber,
                        $dialback_digit_map_digit,
                        $pin_lookup[0]->pin,
                        $pin_lookup[0]->pin
                    );
                }
            }
        }

        return $dialback_string;
    }

    private function getOptionForSearchType($searchType)
    {
        foreach ($this->settings->get("digit_map_search_type") as $digit => $value) {
            if ($value == $searchType) {
                return $digit;
            }
        }
        return 0;
    }

    public function getNumberForDialbackPin($pin)
    {
        return $this->reports->getNumberForDialbackPin($pin);
    }

    public function getDigitResponse($request, $setting, $field = 'SearchType')
    {
        $digitMap = $this->settings->getDigitMap($setting);
        if ($field === 'Digits'
            && $this->settings->has('speech_gathering')
            && json_encode($this->settings->get('speech_gathering'))
            && $request->has('SpeechResult')) {
            $digit = intval($request->get('SpeechResult'));
        } elseif ($request->has($field)) {
            $digit = intval($request->get($field));
        } else {
            return null;
        }

        if (array_key_exists($digit, $digitMap)) {
            return $digitMap[$digit];
        } else {
            return null;
        }
    }

    public function getProvince()
    {
        if ($this->settings->has('sms_bias_bypass') && json_decode($this->settings->get('sms_bias_bypass'))) {
            return "";
        } elseif ($this->settings->has('toll_province_bias')) {
            return $this->settings->get('toll_province_bias');
        } elseif (request()->has('ToState') && strlen(request()->get('ToState')) > 0) {
            return request()->get('ToState'); // Retrieved from Twilio metadata
        } elseif ($this->settings->has('toll_free_province_bias')) {
            return $this->settings->get('toll_free_province_bias'); // Override for Tollfree
        } else {
            return "";
        }
    }
}
