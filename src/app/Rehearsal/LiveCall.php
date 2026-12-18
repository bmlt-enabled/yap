<?php

namespace App\Rehearsal;

use App\Rehearsal\Telephony\CallInfo;

/**
 * A live call leg the harness drives: the caller it placed, or a robot
 * volunteer that answered. It waits on what the leg hears (live transcript)
 * and acts by replacing the leg's TwiML.
 */
class LiveCall
{
    /** Sequence number of the last thing waited for; waits start after it. */
    private int $since;

    public function __construct(
        private Rehearsal $rehearsal,
        public string $party,
        public string $sid,
        private string $transcription,
        private string $language,
        int $after,
    ) {
        $this->since = $after;
    }

    /** Robot sequence number to wait for things heard after. */
    public function mark(): int
    {
        return $this->since = $this->rehearsal->mark();
    }

    /** Everything this leg heard after $after (default: since the call started). */
    public function heard(int $after = 0): string
    {
        return $this->rehearsal->transcript($this->sid, $after);
    }

    /**
     * Wait until this leg hears any of $phrases (after the last thing waited
     * for, or after $after). Fails early when the call ends first.
     *
     * @param string|list<string> $phrases
     */
    public function waitHeard(string|array $phrases, ?int $timeout = null, ?int $after = null): self
    {
        $phrases = (array) $phrases;
        $after ??= $this->since;
        $timeout ??= $this->rehearsal->config->cueTimeout;
        $polls = 0;

        $this->rehearsal->waitFor(
            sprintf('the %s to hear "%s"', $this->party, implode('" or "', $phrases)),
            $timeout,
            function () use ($phrases, $after, &$polls) {
                $this->rehearsal->refresh();
                if (Transcript::containsAny($this->heard($after), $phrases)) {
                    return true;
                }
                // Every few seconds, make sure the call is still up.
                if (++$polls % 5 === 0 && ($info = $this->info())->isOver()) {
                    throw new RehearsalFailed(sprintf(
                        "The %s's call %s ended (%s) before they heard \"%s\". They heard: %s",
                        $this->party,
                        $this->sid,
                        $info->status,
                        implode('" or "', $phrases),
                        Transcript::tail($this->heard($after)),
                    ));
                }

                return false;
            },
            fn () => sprintf('The %s (%s) heard: %s', $this->party, $this->sid, Transcript::tail($this->heard($after))),
        );
        $this->since = $this->rehearsal->mark();
        $this->rehearsal->log("    ✓ {$this->party} heard \"{$phrases[0]}\"");

        return $this;
    }

    /** Assert this leg has not heard any of $phrases after $after. */
    public function expectNotHeard(string|array $phrases, int $after = 0): self
    {
        $this->rehearsal->refresh();
        $heard = $this->heard($after);
        foreach ((array) $phrases as $phrase) {
            if (Transcript::contains($heard, $phrase)) {
                throw new RehearsalFailed("The {$this->party} ({$this->sid}) was not supposed to hear \"{$phrase}\", but heard: " . Transcript::tail($heard));
            }
        }

        return $this;
    }

    public function press(string $digits): self
    {
        $this->rehearsal->log("    ⌨ {$this->party} presses {$digits}");
        $this->rehearsal->telephony->updateCall($this->sid, LegTwiml::press($digits));

        return $this;
    }

    /** Speak $text ($times times, two seconds apart, for a listener who may join late). */
    public function say(string $text, int $times = 1): self
    {
        $this->rehearsal->log("    🗣 {$this->party} says \"{$text}\"");
        $this->rehearsal->telephony->updateCall($this->sid, LegTwiml::say($text, language: $this->language, times: $times));

        return $this;
    }

    public function sayThenHangUp(string $text): self
    {
        $this->rehearsal->log("    🗣 {$this->party} says \"{$text}\" and hangs up");
        $this->rehearsal->telephony->updateCall($this->sid, LegTwiml::sayThenHangUp($text));

        return $this;
    }

    /** Transcribe in $language from now on, and press $digits. */
    public function switchLanguageAndPress(string $language, string $digits): self
    {
        $name = "{$this->party}-" . strtolower($language);
        $this->rehearsal->telephony->updateCall($this->sid, LegTwiml::switchLanguageAndPress(
            $this->rehearsal->robot->transcriptUrl($this->party),
            $this->transcription,
            $name,
            $language,
            $digits,
        ));
        $this->transcription = $name;
        $this->language = $language;

        return $this;
    }

    public function hangUp(): self
    {
        $this->rehearsal->telephony->hangUp($this->sid);

        return $this;
    }

    public function info(): CallInfo
    {
        return $this->rehearsal->telephony->call($this->sid);
    }

    /** Wait for the call to end, and return how it ended. */
    public function waitOver(int $timeout = 30, string $why = 'the call to end'): CallInfo
    {
        return $this->rehearsal->waitFor("{$this->party} {$this->sid}: {$why}", $timeout, function () {
            $info = $this->info();

            return $info->isOver() ? $info : null;
        });
    }
}
