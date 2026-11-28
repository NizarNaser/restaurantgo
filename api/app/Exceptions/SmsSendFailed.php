<?php

namespace App\Exceptions;

use RuntimeException;

/** An SMS could not be sent. The message is safe to show staff. */
class SmsSendFailed extends RuntimeException {}
