module.exports = {
  extends: [ 'plugin:@wordpress/eslint-plugin/recommended' ],
  rules: {
    indent: 'off',
    'react/jsx-indent': 'off',
    'react/jsx-indent-props': 'off',
    // The bare entry reaches into core's private component APIs, which change between WordPress releases.
    'no-restricted-imports': [
      'error',
      {
        paths: [
          {
            name: '@wordpress/dataviews',
            message: "Import from '@wordpress/dataviews/wp' instead.",
          },
        ],
      },
    ],
  },
};
