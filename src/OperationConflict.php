<?php
declare(strict_types=1);

namespace MandatoryPasskeys;

/** The request expired, was used already, or no longer matches the reviewed change. */
final class OperationConflict extends \RuntimeException {}
