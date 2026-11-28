<?php

namespace App\Exceptions;

use RuntimeException;

/** The card's link was already texted — sending again would be a duplicate. */
class SmsAlreadySent extends RuntimeException {}
