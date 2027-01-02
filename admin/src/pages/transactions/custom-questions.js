/**
 * Read the custom form questions and answers saved with a donation.
 *
 * Before 1.7.0 the saved JSON lost its backslashes: "é" became "u00e9", and a
 * quotation mark made the JSON invalid. Those donations are repaired on read.
 */

// Accented letters and typographic punctuation, but not years such as "u2026".
const LOST_CHARACTER =
  /u(00[89a-f][0-9a-f]|0[1-9a-f][0-9a-f]{2}|20(?:1[3-9a-e]|2f|ac))/g;

const SAVED_QUESTION =
  /\{"id":"([^"]*)","type":"([^"]*)","label":"(.*?)"\}(?=,\{"id":|\]$)/g;

/**
 * Restore characters that lost their backslash.
 *
 * @param {string} text Text from a donation saved before 1.7.0.
 * @return {string} Readable text.
 */
function restoreCharacters( text ) {
  return text.replace( LOST_CHARACTER, ( match, code ) =>
    String.fromCharCode( parseInt( code, 16 ) )
  );
}

/**
 * Parse the questions a form asked.
 *
 * @param {string} json Saved questions.
 * @return {Array<{id: string, type: string, label: string}>} Questions.
 */
export function parseQuestions( json ) {
  if ( ! json ) {
    return [];
  }

  // A backslash means the JSON was saved intact.
  const text = json.includes( '\\' ) ? json : restoreCharacters( json );

  try {
    return JSON.parse( text );
  } catch {
    return [ ...text.matchAll( SAVED_QUESTION ) ].map(
      ( [ , id, type, label ] ) => ( { id, type, label } )
    );
  }
}

/**
 * Parse the choices picked in a multiple choice question.
 *
 * @param {string} json Saved choices.
 * @return {string[]} Choices.
 */
export function parseChoices( json ) {
  const text = json.includes( '\\' ) ? json : restoreCharacters( json );

  try {
    return JSON.parse( text );
  } catch {
    return text.replace( /^\["|"\]$/g, '' ).split( '","' );
  }
}
