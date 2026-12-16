<?php

namespace Larowlan\Tl\Tui;

/**
 * What the terminal UI is showing.
 */
enum Mode {

  case Home;
  case Start;
  case Comment;
  case Edit;
  case Alias;
  case Review;
  case Sending;
  case Result;
  case Report;
  case Help;

}
