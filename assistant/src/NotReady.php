<?php
namespace Assistant;

/** The AI service cannot be reached or does not have the model yet, for example while it is still downloading. */
final class NotReady extends \RuntimeException
{
}
