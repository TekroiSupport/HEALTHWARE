<?php

namespace App\Sap\ServiceLayer;

use RuntimeException;

/**
 * SAP could not be reached, or did not answer in time. Always worth retrying.
 */
class SapUnreachable extends RuntimeException {}
