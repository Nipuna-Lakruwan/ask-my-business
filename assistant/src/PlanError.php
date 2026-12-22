<?php
namespace Assistant;

/** A plan the assistant will not run. The message is safe to show to the user. */
final class PlanError extends \RuntimeException
{
}
