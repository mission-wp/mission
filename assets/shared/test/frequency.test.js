/* eslint-env jest */
import { frequencyLabel, frequencySuffix } from '../frequency';

describe( 'frequency wording', () => {
  it( 'names the common schedules', () => {
    expect( frequencyLabel( 'monthly' ) ).toBe( 'Monthly' );
    expect( frequencySuffix( 'monthly' ) ).toBe( '/mo' );
  } );

  it( 'spells out custom schedules', () => {
    expect( frequencyLabel( 'every_2_weeks' ) ).toBe( 'Every 2 weeks' );
    expect( frequencySuffix( 'every_6_months' ) ).toBe( '/6 mo' );
  } );

  it( 'adds nothing to an amount that does not repeat', () => {
    expect( frequencySuffix( 'one_time' ) ).toBe( '' );
    expect( frequencySuffix( undefined ) ).toBe( '' );
  } );
} );
