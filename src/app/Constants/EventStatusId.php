<?php

namespace App\Constants;

class EventStatusId
{
    // Hidden from the admin voicemail list only. Yap before 4.5.3 wrote this
    // on Delete and left the recording in Twilio, so a voicemail with this
    // status may still have its audio there. 4.5.3 and 5.0 betas also wrote
    // it after deleting the recording. "Restore hidden voicemails" clears it.
    const VOICEMAIL_DELETED = 1;

    // The Twilio recording was deleted, then the voicemail was hidden.
    const VOICEMAIL_RECORDING_DELETED = 2;

    // Statuses that keep a voicemail off the admin list.
    const VOICEMAIL_HIDDEN = [self::VOICEMAIL_DELETED, self::VOICEMAIL_RECORDING_DELETED];
}
