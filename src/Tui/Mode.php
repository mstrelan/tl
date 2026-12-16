<?php

namespace Larowlan\Tl\Tui;

/**
 * What the terminal UI is showing.
 */
enum Mode {

  case Home;
  case Start;
  case Command;
  case Comment;
  case Edit;
  case Delete;
  case Alias;
  case Review;
  case Sending;
  case Result;
  case Report;
  case Help;

}
