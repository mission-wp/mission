/**
 * Donor Dashboard — Recurring Donations state and actions.
 *
 * Handles subscription cancel, pause, resume, change amount,
 * and update payment method actions.
 */
import { getContext, getElement } from '@wordpress/interactivity';
import { t } from '@shared/context-i18n';
import {
  amountFieldValue,
  minorToMajor,
  majorToMinor,
  roundToCurrency,
} from '@shared/currencies';
import { formatAmount } from '@shared/currency';
import { buildAppearance } from '@shared/stripe';
import {
  calculateFee,
  calculateTip,
  defaultFixedFee,
  PLATFORM_FEE_RATE,
} from '@shared/fees';
import { showToast } from '../utils/toast';

/**
 * Module-scope Stripe references for the payment method update flow.
 * Only one update modal can be open at a time.
 */
let stripeInstance = null;
let elementsInstance = null;
let paymentElement = null;
let clientSecret = null;

/**
 * Focus trap state — shared across modals (only one open at a time).
 */
let focusTrapCleanup = null;
let previouslyFocused = null;

/**
 * Focusable element selector.
 */
const FOCUSABLE =
  'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

/**
 * Trap focus within a container element.
 *
 * Returns a cleanup function that removes the event listener.
 *
 * @param {HTMLElement} container The element to trap focus within.
 * @return {Function} Cleanup function.
 */
function trapFocus( container ) {
  function handleKeydown( event ) {
    if ( event.key !== 'Tab' ) {
      return;
    }

    const focusable = [ ...container.querySelectorAll( FOCUSABLE ) ].filter(
      ( el ) => el.offsetParent !== null
    );

    if ( focusable.length === 0 ) {
      event.preventDefault();
      return;
    }

    const first = focusable[ 0 ];
    const last = focusable[ focusable.length - 1 ];

    const active = container.ownerDocument.activeElement;

    if ( event.shiftKey && active === first ) {
      event.preventDefault();
      last.focus();
    } else if ( ! event.shiftKey && active === last ) {
      event.preventDefault();
      first.focus();
    }
  }

  container.addEventListener( 'keydown', handleKeydown );

  return () => container.removeEventListener( 'keydown', handleKeydown );
}

/**
 * Set up focus trap on a modal within the current subscription card.
 *
 * @param {HTMLElement} subscriptionEl The subscription card element.
 * @param {string}      modalSelector  Selector for the modal within the card.
 */
function setupModalFocusTrap( subscriptionEl, modalSelector ) {
  previouslyFocused = subscriptionEl.ownerDocument.activeElement;

  // eslint-disable-next-line no-undef -- Browser API.
  requestAnimationFrame( () => {
    const modal = subscriptionEl.querySelector( modalSelector );
    if ( ! modal ) {
      return;
    }

    const content = modal.querySelector( '.mission-dd-modal-content' );
    if ( ! content ) {
      return;
    }

    focusTrapCleanup = trapFocus( content );

    const firstFocusable = content.querySelector( FOCUSABLE );
    if ( firstFocusable ) {
      firstFocusable.focus();
    }
  } );
}

/**
 * Clean up focus trap and restore focus.
 */
function cleanupFocusTrap() {
  if ( focusTrapCleanup ) {
    focusTrapCleanup();
    focusTrapCleanup = null;
  }

  if ( previouslyFocused ) {
    previouslyFocused.focus();
    previouslyFocused = null;
  }
}

/**
 * Format the current date into a short display string.
 *
 * @return {string} e.g. "Mar 25, 2026"
 */
function formatDateNow() {
  return new Date().toLocaleDateString( undefined, {
    month: 'short',
    day: 'numeric',
    year: 'numeric',
  } );
}

/**
 * Format the current date as "Mon YYYY".
 *
 * @return {string} e.g. "Mar 2026"
 */
function formatMonthYear() {
  return new Date().toLocaleDateString( undefined, {
    month: 'short',
    year: 'numeric',
  } );
}

/**
 * Move a subscription from the active list to the cancelled list in context.
 *
 * @param {Object} ctx   The Interactivity API context.
 * @param {number} subId Subscription ID to move.
 */
function moveToCancelled( ctx, subId ) {
  const { recurring } = ctx;
  const index = recurring.activeSubscriptions.findIndex(
    ( s ) => s.id === subId
  );

  if ( index === -1 ) {
    return;
  }

  const sub = recurring.activeSubscriptions[ index ];
  const endMonth = formatMonthYear();
  const period =
    sub.started && endMonth !== sub.started
      ? `${ sub.started.replace( /\d{1,2}, /, '' ) } \u2013 ${ endMonth }`
      : sub.started?.replace( /\d{1,2}, /, '' ) || endMonth;

  recurring.activeSubscriptions.splice( index, 1 );
  recurring.cancelledSubscriptions.unshift( {
    id: sub.id,
    formattedAmount: sub.formattedAmount,
    frequencySuffix: sub.frequencySuffix,
    frequencyLabel: sub.frequencyLabel,
    campaignName: sub.campaignName,
    paymentsMade: sub.paymentsMade,
    totalContributed: sub.totalContributed,
    period,
    cancelled: formatDateNow(),
  } );

  recurring.hasActive = recurring.activeSubscriptions.length > 0;
  recurring.hasCancelled = true;
  recurring.hasAny = true;
}

/**
 * Clean up Stripe Element references.
 */
function cleanupStripe() {
  if ( paymentElement ) {
    paymentElement.unmount();
    paymentElement = null;
  }
  elementsInstance = null;
  stripeInstance = null;
  clientSecret = null;
}

/**
 * Check if any subscription modal is currently open.
 *
 * @param {Object} ctx The Interactivity API context.
 * @return {string|null} 'changeAmount' | 'updatePayment' | null.
 */
export function getOpenModal( ctx ) {
  const subs = ctx.recurring?.activeSubscriptions;
  if ( ! subs ) {
    return null;
  }
  for ( const sub of subs ) {
    if ( sub.changeAmountOpen ) {
      return 'changeAmount';
    }
    if ( sub.updatePaymentOpen ) {
      return 'updatePayment';
    }
  }
  return null;
}

/**
 * Close any open subscription modal and clean up focus.
 *
 * @param {Object} ctx The Interactivity API context.
 */
export function closeAnyModal( ctx ) {
  const subs = ctx.recurring?.activeSubscriptions;
  if ( ! subs ) {
    return;
  }
  for ( const sub of subs ) {
    if ( sub.changeAmountOpen ) {
      sub.changeAmountOpen = false;
      sub.changeError = '';
      sub.changeTipMenuOpen = false;
      sub.changeFeeDetailsOpen = false;
      return;
    }
    if ( sub.updatePaymentOpen ) {
      sub.updatePaymentOpen = false;
      sub.updatePaymentError = '';
      sub.updatePaymentReady = false;
      sub.updatePaymentLoading = false;
      cleanupStripe();
      cleanupFocusTrap();
      return;
    }
  }
}

export const recurringState = {
  get subIsActive() {
    return getContext().sub?.status === 'active';
  },
  get subIsPaused() {
    return getContext().sub?.status === 'paused';
  },
  get subIsPastDue() {
    return getContext().sub?.status === 'past_due';
  },
  get subNeedsCardCheck() {
    const { sub } = getContext();
    return sub?.status === 'past_due' && ! sub.managedElsewhere;
  },
  get subNeedsContact() {
    const { sub } = getContext();
    return sub?.status === 'past_due' && sub.managedElsewhere;
  },
  get subChangeAmountOpen() {
    return getContext().sub?.changeAmountOpen === true;
  },
  get changeFormattedFeeAmount() {
    const sub = getContext().sub;
    if ( ! sub ) {
      return '';
    }
    const base = majorToMinor(
      parseFloat( sub.changeAmountInput ) || 0,
      sub.currency
    );
    const rate = ( sub.stripeFeePercent ?? 2.9 ) / 100;
    const fixed = sub.stripeFeeFixed ?? defaultFixedFee( sub.currency );
    const platform = sub.feeModeFlat ? PLATFORM_FEE_RATE : 0;
    return formatAmount(
      calculateFee( base, rate, fixed, platform, sub.currency ),
      sub.currency
    );
  },
  get changeTipTriggerLabel() {
    const sub = getContext().sub;
    if ( ! sub ) {
      return '0%';
    }
    if ( sub.changeIsCustomTip ) {
      const base = majorToMinor(
        parseFloat( sub.changeAmountInput ) || 0,
        sub.currency
      );
      if ( base <= 0 || sub.changeCustomTipAmount <= 0 ) {
        return '0%';
      }
      const pct = ( sub.changeCustomTipAmount / base ) * 100;
      return pct === Math.floor( pct ) ? `${ pct }%` : `${ pct.toFixed( 1 ) }%`;
    }
    return sub.changeSelectedTipPercent
      ? `${ sub.changeSelectedTipPercent }%`
      : '0%';
  },
  get isChangeTipOptionActive() {
    const ctx = getContext();
    const sub = ctx.sub;
    return (
      ! sub?.changeIsCustomTip &&
      sub?.changeSelectedTipPercent === ctx.changeTipPercent
    );
  },
  get changeCustomTipDisplayValue() {
    const sub = getContext().sub;
    if ( ! sub ) {
      return '0.00';
    }
    return amountFieldValue(
      sub.changeCustomTipInput,
      sub.changeCustomTipAmount,
      sub.currency
    );
  },
  get changeUpdateButtonLabel() {
    const ctx = getContext();
    const sub = ctx.sub;
    if ( ! sub ) {
      return t( ctx, 'update', 'Update' );
    }
    if ( sub.changeLoading ) {
      return t( ctx, 'updating', 'Updating\u2026' );
    }
    const base = majorToMinor(
      parseFloat( sub.changeAmountInput ) || 0,
      sub.currency
    );
    const rate = ( sub.stripeFeePercent ?? 2.9 ) / 100;
    const fixed = sub.stripeFeeFixed ?? defaultFixedFee( sub.currency );
    const platform = sub.feeModeFlat ? PLATFORM_FEE_RATE : 0;
    let total = base;
    if ( sub.changeFeeRecoveryChecked ) {
      total += calculateFee( base, rate, fixed, platform, sub.currency );
    }
    if ( ! sub.feeModeFlat ) {
      if ( sub.changeIsCustomTip ) {
        total += Math.max(
          0,
          roundToCurrency( sub.changeCustomTipAmount || 0, sub.currency )
        );
      } else {
        total += calculateTip(
          base,
          sub.changeSelectedTipPercent,
          sub.currency
        );
      }
    }
    return t(
      ctx,
      'updateTo',
      'Update to %s',
      `${ formatAmount( total, sub.currency ) } ${ sub.frequencySuffix }`
    );
  },
  get changeAmountLabel() {
    const ctx = getContext();
    const newAmount = t( ctx, 'newAmount', 'New amount' );
    return ctx.i18n?.newAmountByFrequency?.[ ctx.sub?.frequency ] || newAmount;
  },
  get subPaymentElementId() {
    const sub = getContext().sub;
    return sub ? `mission-dd-payment-element-${ sub.id }` : '';
  },
  get subUpdatePaymentDisabled() {
    const sub = getContext().sub;
    return sub?.updatePaymentLoading || ! sub?.updatePaymentReady;
  },
  get subUpdatePaymentLabel() {
    const ctx = getContext();
    const sub = ctx.sub;
    if ( sub?.updatePaymentLoading ) {
      return t( ctx, 'updating', 'Updating\u2026' );
    }
    return t( ctx, 'updatePaymentMethod', 'Update Payment Method' );
  },
};

export const recurringActions = {
  *cancelSubscription() {
    const ctx = getContext();
    // eslint-disable-next-line no-alert
    const confirmed = window.confirm(
      t(
        ctx,
        'confirmCancel',
        'Are you sure you want to cancel this recurring donation? This cannot be undone.'
      )
    );

    if ( ! confirmed ) {
      return;
    }

    const sub = ctx.sub;
    const subId = sub.id;

    sub.cancelLoading = true;
    sub.actionError = '';

    try {
      const response = yield fetch(
        `${ ctx.restUrl }donor-dashboard/subscriptions/${ subId }/cancel`,
        {
          method: 'POST',
          credentials: 'same-origin',
          headers: {
            'Content-Type': 'application/json',
            'X-WP-Nonce': ctx.nonce,
          },
        }
      );

      if ( ! response.ok ) {
        const data = yield response.json();
        sub.actionError =
          data.message ||
          t( ctx, 'cancelFailed', 'Failed to cancel. Please try again.' );
        sub.cancelLoading = false;
        return;
      }

      moveToCancelled( ctx, subId );
      showToast(
        ctx,
        t( ctx, 'subscriptionCancelled', 'Subscription cancelled' )
      );
    } catch {
      sub.actionError = t(
        ctx,
        'genericError',
        'Something went wrong. Please try again.'
      );
      sub.cancelLoading = false;
    }
  },

  *pauseSubscription() {
    const ctx = getContext();
    const sub = ctx.sub;

    sub.pauseLoading = true;
    sub.actionError = '';

    try {
      const response = yield fetch(
        `${ ctx.restUrl }donor-dashboard/subscriptions/${ sub.id }/pause`,
        {
          method: 'POST',
          credentials: 'same-origin',
          headers: {
            'Content-Type': 'application/json',
            'X-WP-Nonce': ctx.nonce,
          },
        }
      );

      const data = yield response.json();

      if ( ! response.ok ) {
        sub.actionError =
          data.message ||
          t( ctx, 'pauseFailed', 'Failed to pause. Please try again.' );
        sub.pauseLoading = false;
        return;
      }

      sub.status = data.status;
      sub.pauseLoading = false;
      showToast( ctx, t( ctx, 'subscriptionPaused', 'Subscription paused' ) );
    } catch {
      sub.actionError = t(
        ctx,
        'genericError',
        'Something went wrong. Please try again.'
      );
      sub.pauseLoading = false;
    }
  },

  *resumeSubscription() {
    const ctx = getContext();
    const sub = ctx.sub;

    sub.pauseLoading = true;
    sub.actionError = '';

    try {
      const response = yield fetch(
        `${ ctx.restUrl }donor-dashboard/subscriptions/${ sub.id }/resume`,
        {
          method: 'POST',
          credentials: 'same-origin',
          headers: {
            'Content-Type': 'application/json',
            'X-WP-Nonce': ctx.nonce,
          },
        }
      );

      const data = yield response.json();

      if ( ! response.ok ) {
        sub.actionError =
          data.message ||
          t( ctx, 'resumeFailed', 'Failed to resume. Please try again.' );
        sub.pauseLoading = false;
        return;
      }

      sub.status = data.status;
      sub.pauseLoading = false;
      showToast( ctx, t( ctx, 'subscriptionResumed', 'Subscription resumed' ) );
    } catch {
      sub.actionError = t(
        ctx,
        'genericError',
        'Something went wrong. Please try again.'
      );
      sub.pauseLoading = false;
    }
  },

  // ── Change Amount ──

  openChangeAmount() {
    const ctx = getContext();
    closeAnyModal( ctx );
    const sub = ctx.sub;

    sub.changeAmountOpen = true;
    sub.changeAmountInput = String( minorToMajor( sub.amount, sub.currency ) );
    sub.changeError = '';

    sub.changeFeeRecoveryChecked = sub.feeAmount > 0;
    sub.changeFeeDetailsOpen = false;

    sub.changeTipMenuOpen = false;
    sub.changeIsCustomTip = false;

    if ( sub.feeModeFlat ) {
      sub.changeSelectedTipPercent = 0;
      sub.changeCustomTipAmount = 0;
    } else {
      const currentTipPercent =
        sub.amount > 0
          ? Math.round( ( sub.tipAmount / sub.amount ) * 100 )
          : 15;
      if ( [ 20, 15, 10 ].includes( currentTipPercent ) ) {
        sub.changeSelectedTipPercent = currentTipPercent;
        sub.changeCustomTipAmount = 0;
      } else {
        sub.changeIsCustomTip = true;
        sub.changeSelectedTipPercent = 0;
        sub.changeCustomTipAmount = sub.tipAmount;
      }
    }
  },

  closeChangeAmount() {
    const sub = getContext().sub;
    sub.changeAmountOpen = false;
    sub.changeError = '';
    sub.changeTipMenuOpen = false;
    sub.changeFeeDetailsOpen = false;
  },

  updateChangeAmountInput( event ) {
    getContext().sub.changeAmountInput = event.target.value;
  },

  // ── Change Amount: Fee Recovery ──

  toggleChangeFeeRecovery() {
    const sub = getContext().sub;
    sub.changeFeeRecoveryChecked = ! sub.changeFeeRecoveryChecked;
    sub.changeFeeDetailsOpen = false;
  },

  toggleChangeFeeDetails() {
    const sub = getContext().sub;
    sub.changeFeeDetailsOpen = ! sub.changeFeeDetailsOpen;
  },

  // ── Change Amount: Tip ──

  toggleChangeTipMenu( event ) {
    event.stopPropagation();
    const sub = getContext().sub;
    if ( ! sub.changeTipMenuOpen ) {
      sub.changeTipMenuOpen = true;

      // Position menu so active option aligns over the trigger value.
      const { ref } = getElement();
      const wrap = ref?.closest( '.mission-dd-ca-tip-trigger-wrap' );
      const menu = wrap?.querySelector( '.mission-dd-ca-tip-menu' );
      const triggerValue = wrap?.querySelector(
        '.mission-dd-ca-tip-trigger-value'
      );
      if ( menu && triggerValue ) {
        const wrapRect = wrap.getBoundingClientRect();
        const valueRect = triggerValue.getBoundingClientRect();
        const valueCenterY =
          valueRect.top + valueRect.height / 2 - wrapRect.top;
        const activeOpt =
          menu.querySelector( '.mission-dd-ca-tip-option.active' ) ||
          menu.querySelector( '.mission-dd-ca-tip-option' );
        const options = Array.from(
          menu.querySelectorAll( '.mission-dd-ca-tip-option' )
        );
        const activeIndex = Math.max( 0, options.indexOf( activeOpt ) );
        const optionHeight = 37;
        const activeCenterY = activeIndex * optionHeight + optionHeight / 2;
        menu.style.top = `${ valueCenterY - activeCenterY }px`;
      }
    } else {
      sub.changeTipMenuOpen = false;
    }
  },

  closeChangeTipMenu( event ) {
    if ( ! event.target.closest( '.mission-dd-ca-tip-trigger-wrap' ) ) {
      getContext().sub.changeTipMenuOpen = false;
    }
  },

  selectChangeTipPercent( event ) {
    event.stopPropagation();
    const ctx = getContext();
    const sub = ctx.sub;
    sub.changeSelectedTipPercent = ctx.changeTipPercent;
    sub.changeIsCustomTip = false;
    sub.changeCustomTipAmount = 0;
    sub.changeTipMenuOpen = false;
  },

  selectChangeCustomTip( event ) {
    event.stopPropagation();
    const sub = getContext().sub;
    sub.changeIsCustomTip = true;
    const amount = majorToMinor(
      parseFloat( sub.changeAmountInput ) || 0,
      sub.currency
    );
    sub.changeCustomTipAmount = calculateTip( amount, 15, sub.currency );
    sub.changeSelectedTipPercent = 0;
    sub.changeTipMenuOpen = false;
  },

  updateChangeCustomTipAmount( event ) {
    const sub = getContext().sub;
    const value = parseFloat( event.target.value ) || 0;
    sub.changeCustomTipInput = event.target.value;
    sub.changeCustomTipAmount = majorToMinor( value, sub.currency );
  },

  formatChangeCustomTip() {
    getContext().sub.changeCustomTipInput = null;
  },

  changeTipCustomUp() {
    const sub = getContext().sub;
    sub.changeCustomTipAmount += majorToMinor( 1, sub.currency );
  },

  changeTipCustomDown() {
    const sub = getContext().sub;
    sub.changeCustomTipAmount = Math.max(
      0,
      sub.changeCustomTipAmount - majorToMinor( 1, sub.currency )
    );
  },

  // ── Change Amount: Submit ──

  *submitChangeAmount() {
    const ctx = getContext();
    const sub = ctx.sub;

    const baseAmount = parseFloat( sub.changeAmountInput );

    if ( ! baseAmount || baseAmount < 1 ) {
      sub.changeError = `Please enter an amount of at least ${ formatAmount(
        majorToMinor( 1, sub.currency ),
        sub.currency
      ) }.`;
      return;
    }

    const baseAmountMinor = majorToMinor( baseAmount, sub.currency );

    const feeRate = ( sub.stripeFeePercent ?? 2.9 ) / 100;
    const feeFixed = sub.stripeFeeFixed ?? defaultFixedFee( sub.currency );
    const platformRate = sub.feeModeFlat ? PLATFORM_FEE_RATE : 0;
    const feeAmount = sub.changeFeeRecoveryChecked
      ? calculateFee(
          baseAmountMinor,
          feeRate,
          feeFixed,
          platformRate,
          sub.currency
        )
      : 0;

    const donationAmount = baseAmountMinor + feeAmount;

    let tipAmount = 0;
    if ( ! sub.feeModeFlat ) {
      if ( sub.changeIsCustomTip ) {
        tipAmount = Math.max(
          0,
          roundToCurrency( sub.changeCustomTipAmount || 0, sub.currency )
        );
      } else {
        tipAmount = calculateTip(
          baseAmountMinor,
          sub.changeSelectedTipPercent,
          sub.currency
        );
      }
    }

    sub.changeLoading = true;
    sub.changeError = '';

    try {
      const response = yield fetch(
        `${ ctx.restUrl }donor-dashboard/subscriptions/${ sub.id }/amount`,
        {
          method: 'PUT',
          credentials: 'same-origin',
          headers: {
            'Content-Type': 'application/json',
            'X-WP-Nonce': ctx.nonce,
          },
          body: JSON.stringify( {
            donation_amount: donationAmount,
            tip_amount: tipAmount,
            fee_amount: feeAmount,
          } ),
        }
      );

      if ( ! response.ok ) {
        const data = yield response.json();
        sub.changeError =
          data.message ||
          t( ctx, 'updateFailed', 'Failed to update. Please try again.' );
        sub.changeLoading = false;
        return;
      }

      sub.amount = baseAmountMinor;
      sub.tipAmount = tipAmount;
      sub.feeAmount = feeAmount;
      sub.formattedAmount = formatAmount( baseAmountMinor, sub.currency );
      sub.changeAmountOpen = false;
      sub.changeLoading = false;
      showToast( ctx, t( ctx, 'amountUpdated', 'Donation amount updated' ) );
    } catch {
      sub.changeError = t(
        ctx,
        'genericError',
        'Something went wrong. Please try again.'
      );
      sub.changeLoading = false;
    }
  },

  // ── Update Payment Method ──

  *openUpdatePayment() {
    const ctx = getContext();
    // eslint-disable-next-line @wordpress/no-unused-vars-before-return -- getElement() must be called synchronously at action start.
    const { ref } = getElement();
    const sub = ctx.sub;

    sub.updatePaymentOpen = true;
    sub.updatePaymentError = '';
    sub.updatePaymentReady = false;
    sub.updatePaymentLoading = false;

    if ( ! window.Stripe ) {
      sub.updatePaymentError = t(
        ctx,
        'paymentUnavailable',
        'Payment system unavailable. Please refresh and try again.'
      );
      return;
    }

    try {
      const response = yield fetch(
        `${ ctx.restUrl }donor-dashboard/subscriptions/${ sub.id }/setup-intent`,
        {
          method: 'POST',
          credentials: 'same-origin',
          headers: {
            'Content-Type': 'application/json',
            'X-WP-Nonce': ctx.nonce,
          },
        }
      );

      if ( ! response.ok ) {
        const data = yield response.json();
        sub.updatePaymentError =
          data.message ||
          t(
            ctx,
            'paymentInitFailed',
            'Failed to initialize. Please try again.'
          );
        return;
      }

      const intentData = yield response.json();

      stripeInstance = window.Stripe( ctx.stripePublishableKey, {
        stripeAccount: intentData.connected_account_id,
      } );

      clientSecret = intentData.client_secret;

      const primaryColor = window
        .getComputedStyle( document.documentElement )
        .getPropertyValue( '--mission-primary' )
        .trim();

      elementsInstance = stripeInstance.elements( {
        clientSecret,
        appearance: buildAppearance( primaryColor, ctx.stripeAppearance || {} ),
      } );

      paymentElement = elementsInstance.create( 'payment', {
        layout: 'tabs',
        wallets: { link: 'never' },
      } );

      const container = document.getElementById(
        `mission-dd-payment-element-${ sub.id }`
      );

      if ( container ) {
        paymentElement.mount( container );
      }

      paymentElement.on( 'change', ( event ) => {
        sub.updatePaymentReady = event.complete;
        if ( event.error ) {
          sub.updatePaymentError = event.error.message;
        } else if ( sub.updatePaymentError && ! sub.updatePaymentLoading ) {
          sub.updatePaymentError = '';
        }
      } );

      const card = ref.closest( '.mission-dd-subscription' );
      if ( card ) {
        setupModalFocusTrap( card, '.mission-dd-modal:not([hidden])' );
      }
    } catch ( err ) {
      // eslint-disable-next-line no-console -- Debugging aid.
      console.error( '[Mission] openUpdatePayment error:', err );
      sub.updatePaymentError = t(
        ctx,
        'genericError',
        'Something went wrong. Please try again.'
      );
    }
  },

  closeUpdatePayment() {
    const sub = getContext().sub;
    sub.updatePaymentOpen = false;
    sub.updatePaymentError = '';
    sub.updatePaymentReady = false;
    sub.updatePaymentLoading = false;
    cleanupStripe();
    cleanupFocusTrap();
  },

  *submitUpdatePayment() {
    const ctx = getContext();
    const sub = ctx.sub;

    sub.updatePaymentLoading = true;
    sub.updatePaymentError = '';

    try {
      const { error, setupIntent } = yield stripeInstance.confirmSetup( {
        elements: elementsInstance,
        confirmParams: {
          return_url: window.location.href,
        },
        redirect: 'if_required',
      } );

      if ( error ) {
        sub.updatePaymentError = error.message;
        sub.updatePaymentLoading = false;
        return;
      }

      const response = yield fetch(
        `${ ctx.restUrl }donor-dashboard/subscriptions/${ sub.id }/payment-method`,
        {
          method: 'POST',
          credentials: 'same-origin',
          headers: {
            'Content-Type': 'application/json',
            'X-WP-Nonce': ctx.nonce,
          },
          body: JSON.stringify( {
            payment_method_id: setupIntent.payment_method,
          } ),
        }
      );

      if ( ! response.ok ) {
        const data = yield response.json();
        sub.updatePaymentError =
          data.message ||
          t( ctx, 'updateFailed', 'Failed to update. Please try again.' );
        sub.updatePaymentLoading = false;
        return;
      }

      const pmData = yield response.json();

      const brand = pmData.brand
        ? pmData.brand.charAt( 0 ).toUpperCase() + pmData.brand.slice( 1 )
        : t( ctx, 'card', 'Card' );
      sub.paymentMethod = t(
        ctx,
        'cardEndingIn',
        '%1$s ending in %2$s',
        brand,
        pmData.last4
      );

      if (
        ctx.recurring.activeSubscriptions.length > 0 &&
        ctx.recurring.activeSubscriptions[ 0 ].id === sub.id
      ) {
        ctx.profile.paymentMethod = {
          brand: pmData.brand || 'card',
          last4: pmData.last4,
          expMonth: pmData.exp_month || '',
          expYear: pmData.exp_year || '',
        };
      }

      sub.updatePaymentOpen = false;
      sub.updatePaymentLoading = false;
      cleanupStripe();
      cleanupFocusTrap();
      showToast(
        ctx,
        t( ctx, 'paymentMethodUpdated', 'Payment method updated' )
      );
    } catch {
      sub.updatePaymentError = t(
        ctx,
        'genericError',
        'Something went wrong. Please try again.'
      );
      sub.updatePaymentLoading = false;
    }
  },
};
