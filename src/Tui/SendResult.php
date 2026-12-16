<?php

namespace Larowlan\Tl\Tui;

/**
 * The outcome of sending entries.
 */
class SendResult {

  /**
   * Number of entries sent.
   */
  public int $sent = 0;

  /**
   * Number of entries that were too short to send.
   */
  public int $skipped = 0;

  /**
   * Seconds sent, after rounding.
   */
  public int $seconds = 0;

  /**
   * Error messages keyed by slot ID.
   *
   * @var string[]
   */
  public array $failures = [];

}
