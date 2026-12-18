<?php

namespace App\Support\MachineTranslation;

use RuntimeException;

/** A failure of the service as a whole, not of one text: the run stops and no text is held back for it */
class TranslatorUnavailable extends RuntimeException {}
