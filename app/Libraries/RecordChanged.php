<?php

namespace App\Libraries;

/** An outdated review must never be retried automatically against fresh values. */
final class RecordChanged extends \DomainException
{
}
