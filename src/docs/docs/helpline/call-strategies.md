# Call Strategies

---

Call strategies control how Yap tries volunteers after a caller is routed to **Volunteers** helpline handling. Configure them under **Service Bodies → Configure → Call Handling → Call Strategy**.

These settings apply to voice outdial. SMS volunteer routing uses a separate **SMS Strategy** (Random or Blast) when **Volunteers and SMS** is selected.

For a video walkthrough, see [Call Blasting and other Call Strategies Explained](../videos/call-blasting-and-other-call-strategies-explained).

## Strategy reference

| Call strategy (admin UI) | Behavior |
|---|---|
| **Linear Loop Forever** | Dial volunteers in list order. After the last volunteer, loop back to the first and keep cycling until someone answers or the caller hangs up. |
| **Linear Cycle Once, Then Voicemail** | Dial in order once through the full list. If no one answers, send the caller to voicemail. |
| **Random Loop Forever** | Pick a random volunteer each attempt. Repeat until someone answers or the caller hangs up. |
| **Blasting, Then Voicemail** | Ring **all** active volunteers at the same time. The first person to answer takes the call. If nobody answers within the configured timeout, send the caller to voicemail. |
| **Random Loop Once, Then Voicemail** | Randomize the list once for this call, then dial through that order one time. If no one answers, go to voicemail. |

## Volunteers listed more than once

Yap calls and texts a volunteer once per step, even if they are on shift more than once right now: on two overlapping shifts, or listed on their own and also in a [volunteer group](./volunteer-groups). Numbers are compared ignoring formatting, so `(555) 111-2222` and `+15551112222` count as one volunteer. The first entry in the list decides their place in the order. This applies to every call strategy, to SMS volunteer routing, and to the texts about a voicemail: a responder who is also a primary contact gets one.

## Volunteers already on a call

Before each dial, Yap lists the calls in progress on your Twilio account. A volunteer whose number is on one of them (to or from) is skipped: Yap doesn't ring them, doesn't text them the incoming-call SMS, and moves on to the next volunteer. Numbers are compared ignoring formatting, so `(555) 111-2222` matches `+15551112222`. There is no setting for this.

- **Linear / Random Cycle Once, Then Voicemail**: busy volunteers are skipped. If everyone left is busy, the caller goes to voicemail.
- **Linear / Random Loop Forever**: busy volunteers are skipped. If everyone is busy, Yap dials as before, so the caller keeps waiting for someone to come free.
- **Blasting**: busy volunteers are left out of the blast. If everyone is busy, the caller goes to voicemail.

If the list of calls can't be read (a Twilio error), Yap logs it and dials as if nobody were busy.

Twilio lists a volunteer's call as in progress only once they answer. So that two callers who ask for someone at the same moment don't both ring the same volunteer, Yap also counts a volunteer as busy from the moment it dials them:

- Yap chooses one caller's volunteer at a time per service body, and claims the numbers it is about to dial.
- A claim ends when the leg it was dialed on ends (completed, busy, no-answer, failed or canceled), or at the latest **Call Timeout** plus 30 seconds after the dial. Each leg ends only its own claim, so a volunteer two callers ended up ringing stays claimed until both legs end.
- The second caller skips a claimed volunteer exactly as one already on a call, with the same fallbacks above.
- Once a volunteer presses 1 and joins a caller, every claim of the dial that rang them ends. The volunteer who joined is on a call, which Twilio reports, and anyone else a blast rang is free for the next caller even if their phone is still ringing.
- With blasting, a second caller is left out of every number still ringing for the first caller until someone answers that blast. If all of them are, the second caller goes to voicemail.

Claims are kept per service body. A volunteer listed under two service bodies can still be rung by a caller of each at the same moment; once they answer either call, both service bodies skip them, because the in-progress check covers the whole Twilio account.

Claims and their lock are kept in the same cache store as the call-session locks, `SESSION_BLOCK_STORE` (Laravel's default cache store, `file`, when it is unset). With several web servers that store must be shared, for example `SESSION_BLOCK_STORE=redis`, or two servers can each ring the same volunteer (see [Setup](../general/01-setup.md)). If the store or its lock can't be used, Yap logs a warning and dials as before, without claiming or freeing anyone; claims it already holds expire on their own.

## When Twilio refuses to call a volunteer

Twilio can refuse to place a call at all: the number is invalid, its country is switched off under **Voice → Settings → Geo permissions**, or the account may not make calls. The volunteer's phone never rings. Yap then goes on at once, as if that call had failed:

- **Linear / Random**: the next volunteer is dialed. When no one is left, the caller goes to voicemail. This includes the **Loop Forever** strategies if Twilio refuses every volunteer on shift, since looping would never reach anyone.
- **Blasting**: the refused numbers are left out. If Twilio refuses them all, the caller goes to voicemail straight away.
- If Twilio refuses to send the caller to voicemail too, the caller hears goodbye and the call ends.

The call's report shows **Volunteer Number is Bad** for the refused number, and an alert shows on the **Dashboard** and under **System Health** (see [Refused volunteer calls](../miscellaneous/loggingdebugging#refused-volunteer-calls)).

## Call timeout

**Call Timeout** (seconds) on the same dialog controls how long each outdial leg rings before Yap treats it as no-answer and moves to the next step (next volunteer, blasting completion, or voicemail).

## Blasting details

Blasting is useful when any on-shift volunteer can take the call and you want the shortest wait time.

- All numbers for active volunteers (including members expanded from an enabled [volunteer group](./volunteer-groups)) are dialed simultaneously.
- Twilio connects the caller to the first leg that answers.
- Unanswered blasting legs must complete before voicemail plays; Yap tracks no-answer callbacks so voicemail does not start prematurely.
- Blasting is also used internally for experimental WebChat volunteer SMS notification (see [Experimental Web Widgets](../miscellaneous/experimental-web-widgets)).

## Cycling and dial order

For linear strategies, drag volunteer cards on the **Volunteers** tab to set order. **Include Group** entries expand at dial time; the group card's position in the list matters for linear cycling.

**Random** strategies ignore the visual order when picking the next leg (except **Random Loop Once**, which shuffles once then follows that shuffled order).

## Voicemail fallback

Strategies that include "Then Voicemail" require voicemail to be enabled in call handling for that service body. **Primary Contact Number** receives SMS notification links when configured.

## Related topics

- [Volunteer routing](./volunteer-routing) — enabling routing and test calls
- [Volunteer groups](./volunteer-groups) — group cards on the dial list
- [Voicemail](./voicemail) — recordings and notifications
- [Checking call routing](./checking-call-routing) — troubleshooting
