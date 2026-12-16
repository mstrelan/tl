<?php

namespace Larowlan\Tl\Tui;

use Larowlan\Tl\Slot;

/**
 * A time entry, ready to display.
 */
class Entry {

  /**
   * Constructs a new Entry.
   */
  public function __construct(
    public readonly Slot $slot,
    public readonly string $key,
    public readonly string $title,
    public readonly array $aliases = [],
  ) {}

  /**
   * Gets the slot ID.
   */
  public function id(): int {
    return $this->slot->getId();
  }

  /**
   * Gets the comment, or an empty string.
   */
  public function comment(): string {
    return trim($this->slot->getComment() ?? '');
  }

  /**
   * Is the timer running on this entry.
   */
  public function isRunning(): bool {
    return $this->slot->isOpen();
  }

  /**
   * Has this entry been sent (or written off as too short to send).
   */
  public function isSent(): bool {
    return $this->slot->getRemoteEntryId() !== NULL;
  }

  /**
   * Gets the exact duration in seconds, up to the second if running.
   */
  public function seconds(): int {
    return $this->slot->getDuration(TRUE);
  }

  /**
   * Gets the duration in seconds that the backend will receive.
   */
  public function roundedSeconds(): int {
    return $this->slot->getDuration(TRUE, TRUE);
  }

  /**
   * Is this entry going to round down to nothing.
   */
  public function isTooShort(): bool {
    return $this->roundedSeconds() === 0;
  }

  /**
   * Does this entry need a comment before it can be sent.
   */
  public function needsComment(): bool {
    return !$this->isSent() && $this->comment() === '';
  }

  /**
   * Was this entry started since the given time.
   */
  public function startedSince(int $timestamp): bool {
    return $this->slot->getStart() >= $timestamp;
  }

  /**
   * Gets the portions of this entry worked since the given time.
   *
   * @return array<array{int, int}>
   *   Start and end timestamps.
   */
  public function spansSince(int $timestamp): array {
    $spans = [];
    foreach ($this->slot->getChunks() as $chunk) {
      $end = $chunk->getEnd() ?: time();
      if ($end > $timestamp) {
        $spans[] = [max($timestamp, $chunk->getStart()), $end];
      }
    }
    return $spans;
  }

  /**
   * Gets the seconds worked since the given time, to the nearest 15 minutes.
   */
  public function roundedSecondsSince(int $timestamp): int {
    return Slot::round(array_sum(array_map(fn (array $span) => $span[1] - $span[0], $this->spansSince($timestamp))));
  }

}
