/**
 * How often a recurring donation repeats, for the admin.
 *
 * Common schedules have names (`monthly`); the rest are spelled out, such as
 * `every_2_weeks`. PHP builds the values (Subscriptions\Schedule) and has the
 * same wording (Subscriptions\ScheduleLabels).
 */
import { __, sprintf } from '@wordpress/i18n';

const LABELS = {
  daily: __( 'Daily', 'mission-donation-platform' ),
  weekly: __( 'Weekly', 'mission-donation-platform' ),
  monthly: __( 'Monthly', 'mission-donation-platform' ),
  quarterly: __( 'Quarterly', 'mission-donation-platform' ),
  annually: __( 'Annually', 'mission-donation-platform' ),
  recurring: __( 'Recurring', 'mission-donation-platform' ),
};

const SUFFIXES = {
  daily: __( '/day', 'mission-donation-platform' ),
  weekly: __( '/wk', 'mission-donation-platform' ),
  monthly: __( '/mo', 'mission-donation-platform' ),
  quarterly: __( '/qtr', 'mission-donation-platform' ),
  annually: __( '/yr', 'mission-donation-platform' ),
};

const CUSTOM_LABELS = {
  /* translators: %d: number of days between payments, 2 or more. */
  day: __( 'Every %d days', 'mission-donation-platform' ),
  /* translators: %d: number of weeks between payments, 2 or more. */
  week: __( 'Every %d weeks', 'mission-donation-platform' ),
  /* translators: %d: number of months between payments, 2 or more. */
  month: __( 'Every %d months', 'mission-donation-platform' ),
  /* translators: %d: number of years between payments, 2 or more. */
  year: __( 'Every %d years', 'mission-donation-platform' ),
};

const CUSTOM_SUFFIXES = {
  /* translators: %d: number of days between payments. Short, follows an amount, e.g. "$25.00/10 days". */
  day: __( '/%d days', 'mission-donation-platform' ),
  /* translators: %d: number of weeks between payments. Short, follows an amount, e.g. "$25.00/2 wk". */
  week: __( '/%d wk', 'mission-donation-platform' ),
  /* translators: %d: number of months between payments. Short, follows an amount, e.g. "$25.00/6 mo". */
  month: __( '/%d mo', 'mission-donation-platform' ),
  /* translators: %d: number of years between payments. Short, follows an amount, e.g. "$25.00/2 yr". */
  year: __( '/%d yr', 'mission-donation-platform' ),
};

/**
 * Look up the wording for a schedule.
 *
 * @param {string} frequency Schedule value.
 * @param {Object} named     Wording for the named schedules.
 * @param {Object} custom    Wording for the others, by unit.
 * @return {string|undefined} Undefined when it is not a recurring schedule.
 */
function wording( frequency, named, custom ) {
  if ( named[ frequency ] ) {
    return named[ frequency ];
  }

  const match = /^every_(\d+)_(day|week|month|year)s$/.exec( frequency );

  // eslint-disable-next-line @wordpress/valid-sprintf -- the formats are listed above.
  return match ? sprintf( custom[ match[ 2 ] ], match[ 1 ] ) : undefined;
}

/**
 * Name of a schedule, such as "Monthly" or "Every 2 weeks".
 *
 * @param {string} frequency Schedule value.
 * @return {string} Translated name, or the value itself when unknown.
 */
export function frequencyLabel( frequency ) {
  return wording( frequency, LABELS, CUSTOM_LABELS ) ?? frequency ?? '';
}

/**
 * What follows an amount, such as "/mo" or "/2 wk".
 *
 * @param {string} frequency Schedule value.
 * @return {string} Empty when it is not a recurring schedule.
 */
export function frequencySuffix( frequency ) {
  return wording( frequency, SUFFIXES, CUSTOM_SUFFIXES ) ?? '';
}
