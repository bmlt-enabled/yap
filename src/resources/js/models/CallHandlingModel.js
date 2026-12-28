// CallHandlingModel.js
export const defaultCallHandlingData = {
    volunteer_routing: "helpline_field",
    forced_caller_id: "",
    volunteers_redirect_id: "0",
    call_timeout: "20",
    gender_routing: false,
    call_strategy: "0",
    volunteer_sms_notification: "no_sms",
    sms_strategy: "2",
    primary_contact: "",
    primary_contact_email: "",
    moh: "https://twimlets.com/holdmusic?Bucket=com.twilio.music.classical",
    override_en_US_greeting: "",
    override_en_US_voicemail_greeting: "",
};

// Stored settings come in more than one shape: Yap 4.x saved every field as a
// string ("0" for gender routing off), while 5.0.0 betas and the API also save
// numbers, booleans and nulls. Give the dialog one shape: a real boolean for
// gender_routing and strings for the rest, with defaults for what is missing.
export function normalizeCallHandling(stored) {
    const data = { ...defaultCallHandlingData, ...stored };

    for (const [field, fallback] of Object.entries(defaultCallHandlingData)) {
        data[field] = String(data[field] ?? fallback);
    }
    // The call flow reads this as intval(gender_routing) == 1.
    data.gender_routing = ["1", "true"].includes(data.gender_routing);

    return data;
}

// Compares only the fields the dialog edits.
export function isSameCallHandling(a, b) {
    return Object.keys(defaultCallHandlingData).every((field) => a[field] === b[field]);
}
