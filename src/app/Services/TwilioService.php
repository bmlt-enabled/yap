<?php

namespace App\Services;

use App\Constants\TwilioCallStatus;
use App\Services\FakeTwilio\FakeTwilioHttpClient;
use App\Services\FakeTwilio\FakeTwilioStore;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;
use Twilio\Exceptions\ConfigurationException;
use Twilio\Exceptions\RestException;
use Twilio\Exceptions\TwilioException;
use Twilio\Rest\Client;
use Twilio\TwiML\VoiceResponse;

class TwilioService extends Service
{
    protected Client $client;
    const ANONYMOUS_NUMBER = "266696687";

    public function __construct()
    {
        parent::__construct(App::make(SettingsService::class));
        try {
            $this->client = $this->clientFor(
                $this->settings->get("twilio_account_sid"),
                $this->settings->get("twilio_auth_token")
            );
        } catch (ConfigurationException $e) {
            Log::critical("Missing Twilio Credentials");
            throw $e;
        }
    }

    public function client(): Client
    {
        return $this->client;
    }

    /**
     * A client with the given credentials, for $accountSid's resources when
     * that isn't the credentials' own account.
     */
    public function clientFor(?string $username, ?string $authToken, ?string $accountSid = null): Client
    {
        $httpClient = null;
        if (FakeTwilioStore::enabled()) {
            Log::warning('Twilio fake mode enabled: outbound Twilio API requests are recorded, not sent');
            $httpClient = new FakeTwilioHttpClient(new FakeTwilioStore());
        }

        return new Client($username, $authToken, $accountSid, null, $httpClient);
    }

    public function hup($callSid): void
    {
        $this->client()->calls($callSid)->update(array('status' => TwilioCallStatus::COMPLETED));
    }

    /**
     * Delete a recording from the Twilio account that has it. A 404 from that
     * account's own credentials means it is already gone; from another
     * account's it may only mean that they can't see it.
     *
     * @param array{string, string} $credentials from RecordingCredentialsService
     */
    public function deleteRecording(string $recordingSid, string $accountSid, array $credentials): void
    {
        try {
            $this->clientFor($credentials[0], $credentials[1], $accountSid)->recordings($recordingSid)->delete();
        } catch (RestException $e) {
            if ($e->getStatusCode() === 404 && $credentials[0] === $accountSid) {
                Log::info("Twilio recording {$recordingSid} was already deleted");
                return;
            }

            Log::error("Failed to delete Twilio recording {$recordingSid}: " . $e->getMessage());
            throw $e;
        }
    }

    public function sendSms($message, $from, $to): void
    {
        if (isset($from) && isset($to)
            && str_replace("+", "", $from) != self::ANONYMOUS_NUMBER && $this->mobileCheck($from)) {
            $this->client()->messages->create($from, array("from" => $to, "body" => $message));
        }
    }

    /**
     * The numbers on this account's in-progress calls, both ends (#1738): a
     * volunteer whose number is among them is already on one of yap's calls,
     * e.g. talking to another helpline caller. One API call for the whole
     * account: the list of live calls is short.
     *
     * Each number maps to the numbers at the other end of its calls, so a
     * volunteer number typed in national format is compared in the country
     * Twilio dialed it in (PhoneNumbers::same()).
     *
     * Fails open: if Twilio cannot be asked, nobody counts as busy and calls
     * route as they did before, because a lookup must never stop a call.
     *
     * @return array<string, list<string>> E.164 number => the numbers it is on a call with
     */
    public function busyNumbers(): array
    {
        try {
            $numbers = [];
            foreach ($this->client()->calls->read(['status' => TwilioCallStatus::INPROGRESS]) as $call) {
                foreach ([[$call->to, $call->from], [$call->from, $call->to]] as [$number, $otherEnd]) {
                    if (!is_string($number) || $number === '') {
                        continue;
                    }
                    $numbers[$number] ??= [];
                    if (is_string($otherEnd) && $otherEnd !== '' && !in_array($otherEnd, $numbers[$number], true)) {
                        $numbers[$number][] = $otherEnd;
                    }
                }
            }

            return $numbers;
        } catch (\Throwable $e) {
            Log::warning("Could not list in-progress calls, so no volunteer is skipped as busy: " . $e->getMessage());
            return [];
        }
    }

    public function incrementNoAnswerCount(): void
    {
        // Increment or initialize 'no_answer_count' in the session
        $noAnswerCount = session()->get('no_answer_count', 0) + 1;
        session()->put('no_answer_count', $noAnswerCount);

        // Check if 'no_answer_count' has reached 'no_answer_max'
        if ($noAnswerCount == session()->get('no_answer_max')) {
            $masterCallSid = session()->get('master_callersid');
            $voicemailUrl = session()->get('voicemail_url');

            try {
                if ($this->client()->calls($masterCallSid)->fetch()->status === TwilioCallStatus::INPROGRESS) {
                    Log::debug("Call blasting no answer, calling voicemail.");
                    $this->sendToVoicemail($masterCallSid, $voicemailUrl);
                } else {
                    Log::debug("Caller hung up before we could send to voicemail.");
                }
            } catch (\Throwable $e) {
                // Not counted, so if Twilio repeats the callback it can try again.
                session()->put('no_answer_count', $noAnswerCount - 1);
                throw $e;
            }
        }
    }

    /**
     * Send the caller's live call to voicemail. If Twilio refuses that too
     * there is nobody left to try, so the caller is told goodbye rather than
     * left on hold (#1276).
     */
    public function sendToVoicemail(string $callSid, string $voicemailUrl): void
    {
        try {
            $this->client()->calls($callSid)->update([
                "method" => "GET",
                "url" => $voicemailUrl,
            ]);
        } catch (TwilioException $e) {
            Log::critical("Could not send caller {$callSid} to voicemail, so their call is ended: " . $e->getMessage());
            $this->sayGoodbye($callSid);
        }
    }

    private function sayGoodbye(string $callSid): void
    {
        $twiml = new VoiceResponse();
        $twiml->say($this->settings()->word('thank_you_for_calling_goodbye'))
            ->setVoice($this->settings()->voice())
            ->setLanguage($this->settings()->get('language'));
        $twiml->hangup();

        try {
            $this->client()->calls($callSid)->update(["twiml" => (string) $twiml]);
        } catch (TwilioException $e) {
            Log::critical("Could not say goodbye to caller {$callSid}, hanging up: " . $e->getMessage());
            try {
                $this->hup($callSid);
            } catch (TwilioException $e) {
                Log::critical("Could not hang up on caller {$callSid}: " . $e->getMessage());
            }
        }
    }

    private function mobileCheck($from)
    {
        if (!session()->has('is_mobile')) {
            $isMobile = true;

            if ($this->settings()->has('mobile_check') && json_decode($this->settings()->get('mobile_check'))) {
                $phoneNumber = $this->client()->lookups->v1->phoneNumbers($from)
                    ->fetch(['type' => 'carrier']);

                if ($phoneNumber->carrier['type'] !== 'mobile') {
                    $isMobile = false;
                }
            }

            session()->put('is_mobile', $isMobile);
        }

        return session()->get('is_mobile');
    }
}
