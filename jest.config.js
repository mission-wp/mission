const defaultConfig = require( '@wordpress/scripts/config/jest-unit.config' );

// A timezone west of UTC, so tests catch dates that slip by a day.
process.env.TZ = 'America/New_York';

module.exports = {
  ...defaultConfig,
  moduleNameMapper: {
    ...( defaultConfig.moduleNameMapper || {} ),
    '^@wordpress/interactivity$':
      '<rootDir>/blocks/src/donation-form/test/mocks/interactivity.js',
    '^@shared/(.*)$': '<rootDir>/assets/shared/$1',
  },
};
