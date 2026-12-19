<?php

namespace App\Rehearsal;

use App\Rehearsal\Telephony\CallInfo;
use Illuminate\Support\Carbon;

/**
 * A live call leg the harness drives: the caller it placed, or a robot
 * volunteer that answered. It waits on what the leg hears (live transcript)
 * and acts by replacing the leg's TwiML.
 */
class LiveCall
{
    /** How long after a call ends its last transcript is still waited for. */
    public const TRANSCRIPT_GRACE_SECONDS = 15;

    /** Sequence number of the last thing waited for; waits start after it. */
    private int $since;

    public function __construct(
        private Rehearsal $rehearsal,
        public string $party,
        public string $sid,
        private string $transcription,
        private string $language,
        int $after,
        /** Seconds each TwiML document of this leg holds the line after acting. */
        private int $hold = LegTwiml::HOLD_SECONDS,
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
     * for, or after $after). Fails early when the call ends first and nothing
     * matching arrives within TRANSCRIPT_GRACE_SECONDS of the end.
     *
     * The next wait starts at the transcript segment the phrase started in,
     * not after everything received so far: one segment often holds several
     * prompts ("press one … press three to listen to the just for today"),
     * and the next cue may be later in the same one. An action (press, say,
     * hang up) moves the start past everything heard before it.
     *
     * @param string|list<string> $phrases
     */
    public function waitHeard(string|array $phrases, ?int $timeout = null, ?int $after = null): self
    {
        $phrases = (array) $phrases;
        $after ??= $this->since;
        $timeout ??= $this->rehearsal->config->cueTimeout;
        $polls = 0;
        $resume = null;
        $endedAt = null;

        $this->rehearsal->waitFor(
            sprintf('the %s to hear "%s"', $this->party, implode('" or "', $phrases)),
            $timeout,
            function () use ($phrases, $after, &$polls, &$resume, &$endedAt) {
                $this->rehearsal->refresh();
                $resume = $this->matchStart($phrases, $after);
                if ($resume !== null) {
                    return true;
                }
                // Every few seconds, make sure the call is still up. Once it
                // has ended, keep reading for a while: the transcript of the
                // last words can land after the call is over.
                if ($endedAt === null && ++$polls % 5 === 0 && $this->info()->isOver()) {
                    $endedAt = Carbon::now();
                }
                if ($endedAt !== null && $endedAt->diffInSeconds(Carbon::now(), true) >= self::TRANSCRIPT_GRACE_SECONDS) {
                    $info = $this->info();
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
        $this->since = $resume;
        $heard = $this->heard($after);
        $matched = current(array_filter($phrases, fn (string $phrase) => Transcript::contains($heard, $phrase))) ?: $phrases[0];
        $this->rehearsal->log("    ✓ {$this->party} heard \"{$matched}\"");

        return $this;
    }

    /**
     * Where a wait after one for $phrases should start: just before the
     * transcript segment the first hearing of a phrase starts in. Null when
     * none of $phrases has been heard after $after.
     *
     * @param list<string> $phrases
     */
    private function matchStart(array $phrases, int $after): ?int
    {
        $segments = $this->rehearsal->events('transcript', $after, fn ($e) => $e->callSid === $this->sid);
        $texts = array_map(fn ($e) => $e->text, $segments);
        for ($end = 0; $end < count($segments); $end++) {
            if (!Transcript::containsAny(implode(' ', array_slice($texts, 0, $end + 1)), $phrases)) {
                continue;
            }
            // Heard by segment $end; find the latest segment it starts in.
            for ($start = $end; $start >= 0; $start--) {
                if (Transcript::containsAny(implode(' ', array_slice($texts, $start, $end - $start + 1)), $phrases)) {
                    return $start === 0 ? $after : $segments[$start - 1]->seq;
                }
            }
        }

        return null;
    }

    /** Later waits start after everything heard before this action. */
    private function acted(): void
    {
        $this->since = $this->rehearsal->mark();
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
        $this->acted();
        $this->rehearsal->log("    ⌨ {$this->party} presses {$digits}");
        $this->rehearsal->telephony->updateCall($this->sid, LegTwiml::press($digits, $this->hold));

        return $this;
    }

    /** Speak $text ($times times, two seconds apart, for a listener who may join late). */
    public function say(string $text, int $times = 1): self
    {
        $this->acted();
        $this->rehearsal->log("    🗣 {$this->party} says \"{$text}\"");
        $this->rehearsal->telephony->updateCall($this->sid, LegTwiml::say($text, $this->hold, $this->language, $times));

        return $this;
    }

    public function sayThenHangUp(string $text): self
    {
        $this->acted();
        $this->rehearsal->log("    🗣 {$this->party} says \"{$text}\" and hangs up");
        $this->rehearsal->telephony->updateCall($this->sid, LegTwiml::sayThenHangUp($text));

        return $this;
    }

    /** Transcribe in $language from now on, and press $digits. */
    public function switchLanguageAndPress(string $language, string $digits): self
    {
        $this->acted();
        $name = "{$this->party}-" . strtolower($language);
        $this->rehearsal->telephony->updateCall($this->sid, LegTwiml::switchLanguageAndPress(
            $this->rehearsal->robot->transcriptUrl($this->party),
            $this->transcription,
            $name,
            $language,
            $digits,
            $this->hold,
        ));
        $this->transcription = $name;
        $this->language = $language;

        return $this;
    }

    public function hangUp(): self
    {
        $this->acted();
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
