# Voicemail

---

This is configured through service body call handling, through your call strategy setting.

### Voicemail Recordings

Recordings are now available in the admin portal under "Service Bodies > Call Records" for each respective area.

Each service body's **Voicemail** button on the **Service Bodies** page lists its voicemails. **Play** streams the recording, and **Delete** permanently removes it from Twilio.

Before 4.5.3, Delete only hid a voicemail in Yap and left its recording in Twilio. If a service body still has voicemails like that, its Voicemail list says how many and offers **Restore hidden voicemails**. Restore them, then delete them to remove the recordings from Twilio.

### Voicemail Notifications to SMS

You can set up any volunteer to receive voicemail notifications. Enable the **Responder** checkbox on the volunteer card. See [Volunteer responder](./volunteer-responder) for details.

If you specify a Primary Contact Number, it will SMS a link to the recording that person when a voicemail is left.  You can also comma separate the values if you want it to go to more than one person.

### Voicemail Notifications to Email

You can also optionally use email.  You will have to enable this by adding an email address under the Primary Contact Email.  You can optionally supply a list of comma separated emails for multiple recipients.

You will also need to ensure that the following settings are in your `config.php`.

```php
static $smtp_host = '';             // the smtp server
static $smtp_username = '';         // the smtp username
static $smtp_password = '';         // the smtp password
static $smtp_secure = '';           // either "ssl" (port 465) or more securely "tls" (port 587)
static $smtp_from_address = '';     // the address where the email will be sent from
static $smtp_from_name = '';        // the label name on the from address
```

If you need to, for some reason, to override the port here is another optional setting.

```php
static $smtp_alt_port = '';         // enter the integer for the respective to use
```

If you do not receive an email, check your server logs.  There should be some good information there.  Also the upgrade advisor should give you some information about what might be missing as long as $smtp_host is set.

### Notes about hosting providers

Some hosting providers may not allow you to use external SMTP servers besides theirs.  For example a2hosting, does not allow you to use an external SMTP server like mailgun SMTP, as they block outbound SMTP.  In this case you'd use a2hosting's SMTP services which come with most packages.
