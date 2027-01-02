/**
 * Date formatting utilities.
 *
 * Render dates as <time> elements with a full timestamp in the title attribute.
 */
import { createElement } from '@wordpress/element';

const FULL_DATE_TIME = {
  weekday: 'long',
  year: 'numeric',
  month: 'long',
  day: 'numeric',
  hour: 'numeric',
  minute: '2-digit',
  second: '2-digit',
  timeZoneName: 'short',
};

const FULL_DATE_ONLY = {
  weekday: 'long',
  year: 'numeric',
  month: 'long',
  day: 'numeric',
};

/**
 * Parse a stored timestamp. The server stores UTC without a timezone suffix.
 *
 * @param {string} dateStr Date string (ISO or "YYYY-MM-DD HH:MM:SS").
 * @return {Date} Parsed Date object.
 */
function parseDate( dateStr ) {
  const iso = dateStr.replace( ' ', 'T' );
  return new Date( /T[\d:.]+$/.test( iso ) ? iso + 'Z' : iso );
}

/**
 * Parse the calendar day from a date, ignoring any time.
 *
 * @param {string} dateStr Date string starting with YYYY-MM-DD.
 * @return {Date} Local midnight on that day.
 */
function parseDay( dateStr ) {
  return new Date( `${ dateStr.slice( 0, 10 ) }T00:00:00` );
}

/**
 * Write out a calendar day as plain text.
 *
 * @param {string} dateStr Date string starting with YYYY-MM-DD.
 * @return {string} Short date in the reader's format.
 */
export function formatDayText( dateStr ) {
  return parseDay( dateStr ).toLocaleDateString();
}

/**
 * Write out the day of a timestamp as plain text, for use inside a sentence.
 *
 * @param {string} dateStr Date string.
 * @return {string} Short date in the reader's format and time zone.
 */
export function formatDateText( dateStr ) {
  return parseDate( dateStr ).toLocaleDateString();
}

/**
 * Format a date string as a short date with a full-timestamp title.
 *
 * @param {string} dateStr Date string.
 * @return {JSX.Element|string} <time> element or em-dash for empty dates.
 */
export function formatDate( dateStr ) {
  if ( ! dateStr || dateStr.startsWith( '0000' ) ) {
    return '\u2014';
  }
  const date = parseDate( dateStr );
  return createElement(
    'time',
    {
      dateTime: date.toISOString(),
      title: date.toLocaleString( undefined, FULL_DATE_TIME ),
    },
    date.toLocaleDateString()
  );
}

/**
 * Format a date string as "Mon D, YYYY at H:MM AM/PM" with a full title.
 *
 * @param {string} dateStr Date string.
 * @return {JSX.Element|string} <time> element or em-dash for empty dates.
 */
export function formatDateTime( dateStr ) {
  if ( ! dateStr || dateStr.startsWith( '0000' ) ) {
    return '\u2014';
  }
  const date = parseDate( dateStr );
  const display =
    date.toLocaleDateString( undefined, {
      month: 'short',
      day: 'numeric',
      year: 'numeric',
    } ) +
    ' at ' +
    date.toLocaleTimeString( undefined, {
      hour: 'numeric',
      minute: '2-digit',
    } );
  return createElement(
    'time',
    {
      dateTime: date.toISOString(),
      title: date.toLocaleString( undefined, FULL_DATE_TIME ),
    },
    display
  );
}

/**
 * Format a UTC date string (without timezone suffix) as a short date.
 *
 * Used for timestamps stored without a 'Z' suffix (e.g. note dates).
 *
 * @param {string} dateStr UTC date string without timezone.
 * @return {JSX.Element} <time> element.
 */
export function formatUtcDate( dateStr ) {
  const date = parseDate( dateStr );
  const display = date.toLocaleDateString( undefined, {
    month: 'short',
    day: 'numeric',
    year: 'numeric',
  } );
  return createElement(
    'time',
    {
      dateTime: date.toISOString(),
      title: date.toLocaleString( undefined, FULL_DATE_TIME ),
    },
    display
  );
}

/**
 * Format a date-only string (no time component) with a date-only title.
 *
 * Used for fields like campaign start/end dates.
 *
 * @param {string} dateStr Date string.
 * @return {JSX.Element} <time> element.
 */
export function formatDateOnly( dateStr ) {
  const date = parseDay( dateStr );
  return createElement(
    'time',
    {
      dateTime: dateStr.slice( 0, 10 ),
      title: date.toLocaleString( undefined, FULL_DATE_ONLY ),
    },
    date.toLocaleDateString()
  );
}
