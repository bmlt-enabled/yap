<?php

namespace App\Structures;

class CallConfig
{
    public $voicemail_url;
    public $volunteer_routing_params;
    public $options;
    public $volunteer;
    /** The id yap claimed this call's volunteer under, when it did (#540). */
    public ?string $dial_id = null;
}
