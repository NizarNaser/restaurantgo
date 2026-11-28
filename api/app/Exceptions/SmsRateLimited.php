<?php

namespace App\Exceptions;

use RuntimeException;

/** Sending would exceed the per-phone or per-staff SMS limit. */
class SmsRateLimited extends RuntimeException {}
