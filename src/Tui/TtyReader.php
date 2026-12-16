<?php

namespace Larowlan\Tl\Tui;

use PhpTui\Term\Reader;

/**
 * Reads key presses without blocking.
 *
 * The library's own reader makes STDIN non-blocking. STDOUT usually shares the
 * same terminal handle, so that can cut short what gets drawn.
 */
class TtyReader implements Reader {

  /**
   * The terminal.
   *
   * @var resource
   */
  protected $stream;

  /**
   * Constructs a new TtyReader.
   */
  public function __construct() {
    $this->stream = fopen('/dev/tty', 'r');
    if (!$this->stream) {
      throw new \RuntimeException('Could not open the terminal.');
    }
    stream_set_blocking($this->stream, FALSE);
  }

  /**
   * {@inheritdoc}
   */
  public function read(): ?string {
    $bytes = stream_get_contents($this->stream);
    return $bytes === '' || $bytes === FALSE ? NULL : $bytes;
  }

}
