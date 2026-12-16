<?php

namespace Larowlan\Tl;

/**
 * Defines a class for date helper functions.
 */
class DateHelper {

  /**
   * Gets the start of the month.
   *
   * @param \DateTime|null $start_date
   *   Date to get offset from.
   *
   * @return \DateTime
   *   Start of the month.
   */
  public static function startOfMonth($start_date = NULL) {
    $date = $start_date ?: new \DateTime();
    $date->setDate($date->format('Y'), $date->format('m'), 1)->setTime(0, 0, 0);
    return $date;
  }

  /**
   * Gets the start of the week.
   *
   * @param \DateTime|null $start_date
   *   Date to get offset from.
   *
   * @return \DateTime
   *   Start of the week.
   */
  public static function startOfWeek($start_date = NULL) {
    $date = $start_date ? $start_date->modify(('Sunday' === $start_date->format('l')) ? 'Monday last week' : 'Monday this week') : new \DateTime('this week');
    return $date->setTime(0, 0, 0);
  }

  /**
   * Gets the start of the year.
   *
   * @param \DateTime|null $start_date
   *   Date to get offset from.
   *
   * @return \DateTime
   *   Start of the week.
   */
  public static function startOfYear($start_date = NULL) {
    $date = $start_date ?: new \DateTime();
    $date->setDate($date->format('Y'), 1, 1)->setTime(0, 0);
    return $date;
  }

  /**
   * Gets the start of the financial year.
   *
   * @param \DateTime|null $start_date
   *   Date to get offset from.
   *
   * @return \DateTime
   *   Start of the week.
   */
  public static function startOfFinancialYear($start_date = NULL) {
    $date = $start_date ?: new \DateTime();
    $month = (int) $date->format('m');
    $year = (int) $date->format('Y');
    $date->setDate($month < 7 ? $year - 1 : $year, 7, 1)->setTime(0, 0);
    return $date;
  }

  /**
   * Gets the start of the day.
   *
   * @param \DateTime|null $start_date
   *   Date to get offset from.
   *
   * @return \DateTime
   *   Start of the day.
   */
  public static function startOfDay($start_date = NULL) {
    $date = $start_date ?: new \DateTime();
    return $date->setTime(0, 0, 0);
  }

  /**
   * Gets the start and end of a period.
   *
   * @param string $period
   *   One of day, week, fortnight, month, year or financial.
   * @param \DateTime|null $date
   *   A date within the period, or NULL for the current one. For a fortnight
   *   this is a date within its second week.
   *
   * @return array{\DateTime, \DateTime}
   *   Start and end.
   */
  public static function period(string $period, ?\DateTime $date = NULL): array {
    $start = match ($period) {
      'week' => static::startOfWeek($date),
      'fortnight' => static::startOfWeek($date)->modify('-7 days'),
      'month' => static::startOfMonth($date),
      'year' => static::startOfYear($date),
      'financial' => static::startOfFinancialYear($date),
      default => static::startOfDay($date),
    };
    $end = clone $start;
    match ($period) {
      'week' => $end->modify('+7 days'),
      'fortnight' => $end->modify('+14 days'),
      'month' => $end->modify('+1 month')->modify('-1 second'),
      'year', 'financial' => $end->modify('+1 year')->modify('-1 second'),
      default => $end->modify('+1 day'),
    };
    return [$start, $end];
  }

}
