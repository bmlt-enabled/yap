<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The time zone at a caller's location couldn't be looked up, so meeting
 * results can't be worked out: which day it is there, and which meetings have
 * already started, both depend on it. Callers of MeetingResultsService treat it
 * like any other failed search (the voice flow sends the caller to the
 * helpline fallback).
 */
class TimeZoneLookupException extends RuntimeException
{
}
