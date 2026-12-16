<?php

namespace Larowlan\Tl\Tui;

use PhpTui\Term\Event;
use PhpTui\Term\Event\CharKeyEvent;
use PhpTui\Term\Event\CodedKeyEvent;
use PhpTui\Term\KeyCode;
use PhpTui\Term\KeyModifiers;

/**
 * A single line text field.
 */
class TextInput {

  /**
   * Cursor position, in characters.
   */
  public int $cursor;

  /**
   * Constructs a new TextInput.
   */
  public function __construct(public string $value = '', public string $placeholder = '') {
    $this->cursor = mb_strlen($value);
  }

  /**
   * Gets the trimmed value, falling back to the placeholder.
   */
  public function submitted(): string {
    return trim($this->value) ?: $this->placeholder;
  }

  /**
   * Checks if the placeholder begins with what has been typed, and adds to it.
   */
  public function canComplete(): bool {
    $value = mb_strtolower($this->value);
    $placeholder = mb_strtolower($this->placeholder);
    return $value !== $placeholder && str_starts_with($placeholder, $value);
  }

  /**
   * Fills in the placeholder, if it begins with what has been typed.
   */
  public function complete(): void {
    if ($this->canComplete()) {
      $this->value = $this->placeholder;
      $this->cursor = mb_strlen($this->value);
    }
  }

  /**
   * Edits the value.
   *
   * @return bool
   *   TRUE if the key was used.
   */
  public function handle(Event $event): bool {
    if ($event instanceof CharKeyEvent) {
      if ($event->modifiers & KeyModifiers::CONTROL) {
        return $this->control($event->char);
      }
      $this->splice($this->cursor, 0, $event->char);
      $this->cursor++;
      return TRUE;
    }
    if (!$event instanceof CodedKeyEvent) {
      return FALSE;
    }
    $length = mb_strlen($this->value);
    switch ($event->code) {
      case KeyCode::Left:
        $this->cursor = max(0, $this->cursor - 1);
        return TRUE;

      case KeyCode::Right:
        $this->cursor = min($length, $this->cursor + 1);
        return TRUE;

      case KeyCode::Home:
        $this->cursor = 0;
        return TRUE;

      case KeyCode::End:
        $this->cursor = $length;
        return TRUE;

      case KeyCode::Backspace:
        if ($this->cursor > 0) {
          $this->splice(--$this->cursor, 1);
        }
        return TRUE;

      case KeyCode::Delete:
        $this->splice($this->cursor, 1);
        return TRUE;

      default:
        return FALSE;
    }
  }

  /**
   * Handles the usual shell editing shortcuts.
   */
  protected function control(string $char): bool {
    switch ($char) {
      case 'a':
        $this->cursor = 0;
        return TRUE;

      case 'e':
        $this->cursor = mb_strlen($this->value);
        return TRUE;

      case 'u':
        $this->splice(0, $this->cursor);
        $this->cursor = 0;
        return TRUE;

      case 'w':
        $before = preg_replace('/\S+\s*$/u', '', mb_substr($this->value, 0, $this->cursor));
        $start = mb_strlen($before);
        $this->splice($start, $this->cursor - $start);
        $this->cursor = $start;
        return TRUE;

      case 'h':
        // Some terminals send this for backspace.
        return $this->handle(CodedKeyEvent::new(KeyCode::Backspace));
    }
    return FALSE;
  }

  /**
   * Replaces part of the value.
   */
  protected function splice(int $start, int $length, string $replacement = ''): void {
    $this->value = mb_substr($this->value, 0, $start) . $replacement . mb_substr($this->value, $start + $length);
  }

}
