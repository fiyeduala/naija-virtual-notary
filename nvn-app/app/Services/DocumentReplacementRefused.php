<?php

namespace App\Services;

use RuntimeException;

/** A replacement that became illegal between the form loading and arriving. */
class DocumentReplacementRefused extends RuntimeException
{
}
