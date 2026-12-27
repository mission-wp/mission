/**
 * Page object for the donation form block.
 *
 * Encapsulates common interactions so test files stay clean.
 */
class DonationFormPage {
  /**
   * @param {import('@playwright/test').Page}    page Playwright page.
   * @param {import('@playwright/test').Locator} form Form root, for pages with several forms.
   */
  constructor( page, form = page.locator( '.mission-donation-form' ) ) {
    this.page = page;
    this.form = form;
  }

  /**
   * Navigate to the campaign frontend page.
   *
   * @param {string} url Campaign URL.
   */
  async goto( url ) {
    await this.page.goto( url );
    await this.form.waitFor( { state: 'visible' } );
  }

  // ---------------------------------------------------------------------------
  // Step 1 — Amount selection
  // ---------------------------------------------------------------------------

  /**
   * Click a preset amount button by its displayed text.
   *
   * @param {string} text The amount text (e.g. "$25").
   */
  async selectAmount( text ) {
    // Ensure the text includes ".00" for exact matching.
    const label = text.includes( '.' ) ? text : `${ text }.00`;
    const button = this.form.getByRole( 'button', {
      name: label,
      exact: true,
    } );
    const active = this.form
      .locator( '.mission-df-amount-btn.active' )
      .filter( { hasText: label } );

    // Preset buttons are server-rendered, so the first click can land before
    // hydration attaches the handler (same race as openTipMenu). Click until
    // the active state confirms the selection took.
    for ( let attempt = 0; attempt < 3; attempt++ ) {
      await button.click();
      try {
        await active.waitFor( { state: 'attached', timeout: 1500 } );
        return;
      } catch {
        await this.page.waitForTimeout( 200 );
      }
    }
    throw new Error( `Amount ${ label } was not selected after 3 attempts.` );
  }

  /**
   * Enter a custom amount.
   *
   * @param {string} value The amount to type (e.g. "75").
   */
  async enterCustomAmount( value ) {
    const otherBtn = this.form.locator( '.mission-df-amount-btn--other' );
    if ( await otherBtn.isVisible() ) {
      await otherBtn.click();
    }
    const input = this.form.locator( '.mission-df-other-field' );
    await input.fill( value );
  }

  /**
   * Click the "One Time" frequency button.
   */
  async selectOneTime() {
    await this.form.locator( '.mission-df-frequency-btn' ).first().click();
  }

  /**
   * Click the "Ongoing" frequency button.
   */
  async selectOngoing() {
    await this.form.locator( '.mission-df-frequency-btn' ).last().click();
  }

  /**
   * Click the Continue button (step 1 → step 2/3).
   */
  async clickContinue() {
    await this.form.locator( '.mission-df-btn--primary' ).first().click();
  }

  // ---------------------------------------------------------------------------
  // Step 1 — Tribute / Dedication
  // ---------------------------------------------------------------------------

  /**
   * Enable the tribute checkbox.
   */
  async enableTribute() {
    await this.form
      .locator( '.mission-df-tribute' )
      .locator( 'input[type="checkbox"]' )
      .check();
  }

  /**
   * Fill the honoree name field.
   *
   * @param {string} name Honoree name.
   */
  async fillHonoreeName( name ) {
    await this.form.locator( 'input[id$="honoree-name"]' ).fill( name );
  }

  /**
   * Toggle the "Notify someone" button.
   */
  async enableNotification() {
    await this.form.locator( '.mission-df-tribute-notify-link' ).click();
  }

  // ---------------------------------------------------------------------------
  // Payment step — Donor info
  // ---------------------------------------------------------------------------

  /**
   * Fill donor information fields.
   *
   * @param {Object} info           Donor info.
   * @param {string} info.firstName First name.
   * @param {string} info.lastName  Last name.
   * @param {string} info.email     Email address.
   */
  async fillDonorInfo( { firstName, lastName, email } ) {
    await this.form.locator( 'input[id$="first-name"]' ).fill( firstName );
    await this.form.locator( 'input[id$="last-name"]' ).fill( lastName );
    await this.form.locator( 'input[id$="email"]' ).fill( email );
  }

  /**
   * Toggle the fee recovery checkbox.
   */
  async toggleFeeRecovery() {
    // The checkbox is inside the fee details panel — expand it first if hidden.
    const details = this.form.locator( '.mission-df-fee-details' );
    if ( ! ( await details.isVisible() ) ) {
      await this.form.locator( '.mission-df-fee-edit' ).click();
      await details.waitFor( { state: 'visible' } );
    }
    await details.locator( 'input[type="checkbox"]' ).click();
  }

  /**
   * Open the tip menu, retrying if the first click gets swallowed by the
   * Interactivity API hydration race or by the `wp-on-document--click`
   * outside-click handler firing against its own opening click.
   */
  async openTipMenu() {
    const menu = this.form.locator( '.mission-df-tip-menu' );

    if ( await menu.isVisible() ) {
      return menu;
    }

    // Wait for the trigger to be fully interactive (not just attached) before
    // clicking. Avoids the case where Interactivity API handlers haven't hooked up yet.
    const trigger = this.form.locator( '.mission-df-tip-trigger' );
    await trigger.waitFor( { state: 'visible' } );

    for ( let attempt = 0; attempt < 3; attempt++ ) {
      await trigger.click();
      try {
        await menu.waitFor( { state: 'visible', timeout: 1500 } );
        return menu;
      } catch {
        // Click didn't open the menu. Brief pause before retry.
        await this.page.waitForTimeout( 200 );
      }
    }

    throw new Error( 'Tip menu did not open after 3 attempts.' );
  }

  /**
   * Open the tip menu and select a percentage.
   *
   * @param {number} percent Tip percentage (e.g. 15).
   */
  async selectTip( percent ) {
    const menu = await this.openTipMenu();

    await this.form
      .locator( '.mission-df-tip-option' )
      .filter( { hasText: new RegExp( `^${ percent }%$` ) } )
      .click();

    // Wait for the menu to close so a subsequent action sees a clean state.
    await menu.waitFor( { state: 'hidden' } );
  }

  /**
   * Switch to a custom tip and return its input once it is usable.
   *
   * @return {Promise<import('@playwright/test').Locator>} The tip input.
   */
  async openCustomTip() {
    const menu = await this.openTipMenu();

    await this.form.locator( '.mission-df-tip-option--other' ).click();
    await menu.waitFor( { state: 'hidden' } );

    // Wait for the custom-tip input to actually become interactive before
    // filling it — the Interactivity API toggles visibility reactively
    // and Playwright's fill can race against that.
    const input = this.form.locator( '.mission-df-tip-custom-input' );
    await input.waitFor( { state: 'visible' } );
    return input;
  }

  /**
   * Enter a custom tip amount in one go.
   *
   * @param {string} value Tip amount (e.g. "3").
   */
  async enterCustomTip( value ) {
    const input = await this.openCustomTip();
    await input.fill( value );
  }

  /**
   * Replace the custom tip by typing it key by key, as a donor would.
   *
   * @param {string} value Tip amount (e.g. "25").
   * @return {Promise<import('@playwright/test').Locator>} The tip input.
   */
  async typeCustomTip( value ) {
    const input = await this.openCustomTip();
    await input.click( { clickCount: 3 } );
    await input.pressSequentially( value, { delay: 50 } );
    return input;
  }

  /**
   * Fill the Stripe Payment Element test card inside its iframe.
   *
   * @param {string} cardNumber Card number (default: Stripe test success card).
   */
  async fillStripeCard( cardNumber = '4242424242424242' ) {
    // Wait for the Payment Element to load.
    const paymentElement = this.form.locator( '.mission-df-payment-element' );
    await paymentElement.waitFor( { state: 'visible' } );

    // Stripe Payment Element renders nested iframes. Find the one
    // containing the card number field.
    const cardFrame = paymentElement
      .frameLocator( 'iframe[name*="__privateStripeFrame"]' )
      .first();

    // Stripe can clear a field filled while it is still setting up, and an
    // incomplete card never submits. Refill until every value is kept.
    const fields = [
      [ '[name="cardnumber"], [name="number"]', cardNumber ],
      [ '[name="exp-date"], [name="expiry"]', '12/30' ],
      [ '[name="cvc"]', '123' ],
      [ '[name="postalCode"], [name="zip"]', '12345' ],
    ];
    await cardFrame
      .locator( fields[ 0 ][ 0 ] )
      .waitFor( { state: 'visible', timeout: 15000 } );

    let missing = fields;
    for ( let attempt = 0; attempt < 3 && missing.length; attempt++ ) {
      for ( const [ selector, value ] of missing ) {
        const input = cardFrame.locator( selector );
        // The postal code is only shown for some card countries.
        if ( await input.isVisible() ) {
          await input.fill( value );
        }
      }
      await this.waitForStableHeight( paymentElement );

      missing = [];
      for ( const field of fields ) {
        const input = cardFrame.locator( field[ 0 ] );
        if (
          ( await input.isVisible() ) &&
          ( await input.inputValue() ).replace( /[^\d/]/g, '' ) !== field[ 1 ]
        ) {
          missing.push( field );
        }
      }
    }
    if ( missing.length ) {
      throw new Error( 'Stripe did not keep the card details.' );
    }
  }

  /**
   * Wait until an element's height stops changing.
   *
   * Stripe adds legal text once the card is complete, which pushes the Donate
   * button down, and a click during that can miss it.
   *
   * @param {import('@playwright/test').Locator} locator Element to watch.
   */
  async waitForStableHeight( locator ) {
    let height;
    let stableChecks = 0;
    for ( let i = 0; i < 40 && stableChecks < 5; i++ ) {
      await this.page.waitForTimeout( 100 );
      const box = await locator.boundingBox();
      stableChecks = box?.height === height ? stableChecks + 1 : 0;
      height = box?.height;
    }
  }

  /**
   * Click the Donate button.
   */
  async clickDonate() {
    await this.form.locator( '.mission-df-donate-btn' ).click();
  }

  /**
   * Click the back link to return to the previous step.
   */
  async clickBack() {
    await this.form.locator( '.mission-df-back-link' ).click();
  }

  // ---------------------------------------------------------------------------
  // Assertions
  // ---------------------------------------------------------------------------

  /**
   * Assert the form shows the success state.
   *
   * @param {import('@playwright/test').expect} expect Playwright expect.
   */
  async expectSuccess( expect ) {
    await expect( this.form.locator( '.mission-df-success' ) ).toBeVisible( {
      timeout: 30000,
    } );
  }

  /**
   * Assert a payment error is visible.
   *
   * @param {string}                            text   Expected error text.
   * @param {import('@playwright/test').expect} expect Playwright expect.
   */
  async expectPaymentError( text, expect ) {
    await expect( this.form.locator( '.mission-df-card-error' ) ).toContainText(
      text,
      { timeout: 15000 }
    );
  }

  /**
   * Get the selected (active) amount button text.
   *
   * @return {Promise<string>} Selected amount button text.
   */
  async getSelectedAmountText() {
    return this.form
      .locator( '.mission-df-amount-btn.active' )
      .first()
      .textContent();
  }

  /**
   * Check if the tip section is visible.
   *
   * @return {Promise<boolean>} Whether tip section is visible.
   */
  async isTipVisible() {
    return this.form.locator( '.mission-df-tip' ).isVisible();
  }
}

module.exports = { DonationFormPage };
