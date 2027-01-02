/**
 * Pure utility functions for the donation form.
 *
 * Extracted from view.js so they can be tested in isolation and reused.
 */
import { majorToMinor, roundToCurrency } from '@shared/currencies';
import { calculateTip, defaultFixedFee, getTipTier } from '@shared/fees';
import { isTipSuppressed } from '@shared/tip-guard';

/** Tip guard options: parts of the tip section that must be visible. */
export const TIP_GUARD_OPTS = {
  essentials: [ '.mission-df-tip-text', '.mission-df-tip-trigger' ],
};

/**
 * Get the effective donation amount in minor units.
 *
 * @param {Object} ctx Interactivity context.
 * @return {number} Amount in minor units.
 */
export function getEffectiveAmount( ctx ) {
  if ( ctx.isCustomAmount && ctx.customAmountValue ) {
    return (
      majorToMinor(
        parseFloat( ctx.customAmountValue ),
        ctx.settings.currency || 'USD'
      ) || 0
    );
  }
  return ctx.selectedAmount || 0;
}

/**
 * Get the amounts array for a given frequency key.
 *
 * @param {Object} ctx       Interactivity context.
 * @param {string} frequency Frequency key (e.g. 'one_time', 'monthly').
 * @return {number[]} Amounts in minor units.
 */
export function getAmountsForFrequency( ctx, frequency ) {
  return (
    ctx.amountsByFrequency?.[ frequency ] ||
    ctx.amountsByFrequency?.one_time ||
    []
  );
}

/**
 * Reset the selected amount when switching frequency.
 *
 * Uses the per-frequency default if set, otherwise falls back to the first
 * amount in the frequency's list.
 *
 * @param {Object} ctx       Interactivity context.
 * @param {string} frequency Frequency key.
 */
export function resetAmountForFrequency( ctx, frequency ) {
  const amounts = getAmountsForFrequency( ctx, frequency );
  const defaultAmt = ctx.defaultAmounts?.[ frequency ];
  ctx.selectedAmount = defaultAmt ?? amounts[ 0 ] ?? 0;
  ctx.isCustomAmount = false;
  ctx.customAmountValue = '';
}

/**
 * Get the fee rate and fixed amount from the Interactivity context.
 *
 * @param {Object} ctx Interactivity context.
 * @return {{ rate: number, fixed: number }} rate as decimal (e.g. 0.029), fixed in minor units.
 */
export function getFeeParams( ctx ) {
  const percent = ctx.stripeFeePercent ?? 2.9;
  const fixed =
    ctx.stripeFeeFixed ?? defaultFixedFee( ctx.settings?.currency || 'USD' );
  return { rate: percent / 100, fixed };
}

export { calculateFee, calculateTip } from '@shared/fees';

/**
 * Get the tip tier for the donation amount in the form.
 *
 * @param {Object} ctx Interactivity context.
 * @return {{ defaultPercent: number, options: number[] }} Tip tier.
 */
export function getFormTipTier( ctx ) {
  return getTipTier( getEffectiveAmount( ctx ), ctx.settings?.currency );
}

/**
 * Get the tip percentage in effect.
 *
 * A null selection means the donor hasn't picked one, so the default follows
 * the donation amount. A percentage they picked is kept if the amount changes.
 *
 * @param {Object} ctx    Interactivity context.
 * @param {number} amount Donation amount in minor units.
 * @return {number} Tip percentage.
 */
export function getTipPercent( ctx, amount ) {
  return (
    ctx.selectedTipPercent ??
    getTipTier( amount, ctx.settings?.currency ).defaultPercent
  );
}

/**
 * Get tip amount for a given context.
 *
 * Returns the custom tip amount if in custom tip mode,
 * otherwise calculates from the selected percentage.
 *
 * @param {Object} ctx    Interactivity context.
 * @param {number} amount Donation amount in minor units.
 * @return {number} Tip in minor units.
 */
export function getTipAmount( ctx, amount ) {
  const currency = ctx.settings?.currency || 'USD';
  if ( ctx.isCustomTip ) {
    return Math.max( 0, roundToCurrency( ctx.customTipAmount || 0, currency ) );
  }
  return calculateTip( amount, getTipPercent( ctx, amount ), currency );
}

/**
 * Resolve the tip and fee mode to submit, falling back to the flat platform
 * fee when custom code has hidden the tip section.
 *
 * Touches the DOM (via the tip guard) unlike the rest of this module.
 *
 * @param {Object}   ctx    Interactivity context.
 * @param {?Element} root   Form root element.
 * @param {number}   amount Donation amount in minor units.
 * @return {{ tipAmount: number, feeMode: string, tipHidden: boolean }} Submit values.
 */
export function resolveSubmitTip( ctx, root, amount ) {
  const tipEnabled = !! ctx.settings?.tipEnabled;
  const tipHidden =
    tipEnabled &&
    isTipSuppressed(
      root?.querySelector( '.mission-df-tip' ) ?? null,
      root,
      TIP_GUARD_OPTS
    );
  const tipMode = tipEnabled && ! tipHidden;
  return {
    tipHidden,
    tipAmount: tipMode ? getTipAmount( ctx, amount ) : 0,
    feeMode: tipMode ? 'tip' : 'flat',
  };
}

/**
 * Zero the tip in form state so the displayed total matches a tip-less charge.
 *
 * @param {Object} ctx Interactivity context.
 */
export function zeroTip( ctx ) {
  ctx.selectedTipPercent = 0;
  ctx.isCustomTip = false;
  ctx.customTipAmount = 0;
}

/**
 * Get the step number for the payment step.
 *
 * @param {Object} ctx Interactivity context.
 * @return {number} 2 or 3 depending on whether custom fields exist.
 */
export function getPaymentStep( ctx ) {
  return ctx.hasCustomFields ? 3 : 2;
}

/**
 * Validate required custom fields.
 *
 * @param {Object} ctx Interactivity context.
 * @return {boolean} True if all required fields pass.
 */
export function validateCustomFields( ctx ) {
  const errors = {};
  let valid = true;

  for ( const field of ctx.customFields ) {
    if ( ! field.required ) {
      continue;
    }

    const value = ctx.customFieldValues?.[ field.id ];

    if ( field.type === 'checkbox' ) {
      if ( ! value ) {
        errors[ field.id ] = true;
        valid = false;
      }
    } else if ( field.type === 'multiselect' ) {
      if ( ! Array.isArray( value ) || value.length === 0 ) {
        errors[ field.id ] = true;
        valid = false;
      }
    } else if ( ! value || ( typeof value === 'string' && ! value.trim() ) ) {
      errors[ field.id ] = true;
      valid = false;
    }
  }

  ctx.customFieldErrors = errors;
  return valid;
}
