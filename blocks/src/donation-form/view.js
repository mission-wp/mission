/**
 * Donation form frontend — Interactivity API store.
 */
import {
  store,
  getContext,
  getElement,
  withScope,
} from '@wordpress/interactivity';
import { formatAmount } from '@shared/currency';
import { t } from '@shared/context-i18n';
import {
  getEffectiveAmount,
  getAmountsForFrequency,
  resetAmountForFrequency,
  getFeeParams,
  calculateFee,
  calculateTip,
  getTipAmount,
  getPaymentStep,
  validateCustomFields,
  resolveSubmitTip,
  zeroTip,
  TIP_GUARD_OPTS,
} from './utils';
import { isTrustedEvent, watchTipVisibility } from '@shared/tip-guard';
import { amountFieldValue, majorToMinor } from '@shared/currencies';
import { PLATFORM_FEE_RATE } from '@shared/fees';
import {
  PRE_CHARGE_DEADLINE_MS,
  CONFIRM_SLOW_NOTICE_MS,
  RECORD_DONATION_DEADLINE_MS,
  withDeadline,
  buildAppearance,
  buildElementsOptions,
  buildPaymentElementOptions,
  getPaymentConfig,
  paymentIntentIdFrom,
} from '@shared/stripe';

const PRE_CHARGE_TIMEOUT_MESSAGE =
  'The payment could not be started. Please check your connection and try again.';

/**
 * Get the platform fee rate for fee recovery calculations.
 *
 * Returns the platform rate when tips are disabled (flat fee mode) so
 * fee recovery covers both Stripe and platform fees.
 *
 * @param {Object} ctx Interactivity context.
 * @return {number} Platform rate as decimal (0.03 or 0).
 */
function getPlatformRate( ctx ) {
  return ctx.settings.tipEnabled ? 0 : PLATFORM_FEE_RATE;
}

// Stripe objects are kept per form instance, keyed by the form's root
// element, so multiple donation forms on one page don't clobber each
// other. Deliberately outside the reactive context: proxying Stripe's
// internals breaks them.
const stripeStateByForm = new WeakMap();

// Active tip visibility watchers, keyed by form root like the Stripe state.
const tipWatchByForm = new WeakMap();

/**
 * Find the donation form root containing an element.
 *
 * @param {Element|null} el Any element inside a donation form block.
 * @return {?Element} The form root, or null.
 */
function getFormRoot( el ) {
  return (
    el?.closest(
      '[data-wp-interactive="mission-donation-platform/donation-form"]'
    ) ?? null
  );
}

/**
 * Get (or create) the Stripe state for the form containing an element.
 *
 * @param {Element|null} el Any element inside a donation form block.
 * @return {?Object} Mutable { stripe, elements, isRecurring, appearance }, or null.
 */
function getStripeState( el ) {
  const root = getFormRoot( el );
  if ( ! root ) {
    return null;
  }
  let state = stripeStateByForm.get( root );
  if ( ! state ) {
    state = {
      stripe: null,
      elements: null,
      isRecurring: false,
      appearance: null,
    };
    stripeStateByForm.set( root, state );
  }
  return state;
}

/**
 * Focus the payment error container within the form.
 *
 * @param {Element} ref Element inside the form.
 */
function focusPaymentError( ref ) {
  const form = getFormRoot( ref );
  const errorEl = form?.querySelector( '.mission-df-card-error' );
  if ( errorEl ) {
    errorEl.setAttribute( 'tabindex', '-1' );
    errorEl.focus();
  }
}

/**
 * Focus the active step's heading after a step transition.
 *
 * @param {Element} ref Element inside the form.
 */
function focusStepHeading( ref ) {
  const form = getFormRoot( ref );
  const heading = form?.querySelector(
    '.mission-df-step.active .mission-df-step-title'
  );
  if ( heading ) {
    heading.setAttribute( 'tabindex', '-1' );
    heading.focus();
  }
}

const { callbacks } = store( 'mission-donation-platform/donation-form', {
  state: {
    get currentAmounts() {
      const ctx = getContext();
      return getAmountsForFrequency( ctx, ctx.selectedFrequency );
    },
    get currentFrequencyHasDescriptions() {
      const ctx = getContext();
      const descs = ctx.amountDescriptions?.[ ctx.selectedFrequency ];
      if ( ! descs ) {
        return false;
      }
      return Object.values( descs ).some( ( d ) => d && d.trim() );
    },
    get isOngoing() {
      return getContext().isOngoing;
    },
    get frequencyDropdownOpen() {
      return getContext().frequencyDropdownOpen;
    },
    get isCustomAmount() {
      return getContext().isCustomAmount;
    },
    get showMinimumWarning() {
      const ctx = getContext();
      if ( ! ctx.isCustomAmount || ! ctx.customAmountValue ) {
        return false;
      }
      const amount = majorToMinor(
        parseFloat( ctx.customAmountValue ),
        ctx.settings.currency || 'USD'
      );
      return amount > 0 && amount < ( ctx.settings.minimumAmount || 0 );
    },
    get isNotifyEmail() {
      return getContext().notifyMethod === 'email';
    },
    get isNotifyMail() {
      return getContext().notifyMethod === 'mail';
    },
    get hasCustomFieldError() {
      const ctx = getContext();
      return !! ctx.customFieldErrors?.[ ctx.fieldId ];
    },
    get isMultiselectOpen() {
      const ctx = getContext();
      return ctx.openMultiselectId === ctx.fieldId;
    },
    get tributeChecked() {
      return getContext().tributeChecked;
    },
    get feeRecoveryChecked() {
      return getContext().feeRecoveryChecked;
    },
    get showFeeDetails() {
      return getContext().showFeeDetails;
    },
    get selectedTipPercent() {
      return getContext().selectedTipPercent;
    },
    get tipMenuOpen() {
      return getContext().tipMenuOpen;
    },
    get isCustomTip() {
      return getContext().isCustomTip;
    },
    get customTipAmount() {
      return getContext().customTipAmount;
    },
    get tributeType() {
      return getContext().tributeType;
    },
    get honoreeName() {
      return getContext().honoreeName;
    },
    get honoreeEmail() {
      return getContext().honoreeEmail;
    },
    get notifyEnabled() {
      return getContext().notifyEnabled;
    },
    get notifyName() {
      return getContext().notifyName;
    },
    get notifyEmail() {
      return getContext().notifyEmail;
    },
    get notifyMethod() {
      return getContext().notifyMethod;
    },
    get isAnonymous() {
      return getContext().isAnonymous;
    },
    get firstName() {
      return getContext().firstName;
    },
    get lastName() {
      return getContext().lastName;
    },
    get email() {
      return getContext().email;
    },
    get stepDirection() {
      return getContext().stepDirection;
    },
    get leavingStep() {
      return getContext().leavingStep;
    },
    get isSubmitting() {
      return getContext().isSubmitting;
    },
    get confirmTakingLong() {
      return getContext().confirmTakingLong;
    },
    get paymentError() {
      return getContext().paymentError;
    },
    get paymentSuccess() {
      return getContext().paymentSuccess;
    },
    get honoreeNameError() {
      return getContext().honoreeNameError;
    },
    get notifyNameError() {
      return getContext().notifyNameError;
    },
    get notifyEmailError() {
      return getContext().notifyEmailError;
    },
    get firstNameError() {
      return getContext().firstNameError;
    },
    get lastNameError() {
      return getContext().lastNameError;
    },
    get emailError() {
      return getContext().emailError;
    },
    get phone() {
      return getContext().phone;
    },
    get phoneError() {
      return getContext().phoneError;
    },
    get comment() {
      return getContext().comment;
    },
    get commentChecked() {
      return getContext().commentChecked;
    },
  },
  actions: {
    selectOneTime() {
      const ctx = getContext();
      ctx.isOngoing = false;
      ctx.selectedFrequency = 'one_time';
      ctx.frequencyDropdownOpen = false;
      resetAmountForFrequency( ctx, 'one_time' );
    },
    selectOngoing() {
      const ctx = getContext();
      ctx.isOngoing = true;
      const freq = ctx.recurringFrequencies.includes( 'monthly' )
        ? 'monthly'
        : ctx.recurringFrequencies[ 0 ] || 'monthly';
      ctx.selectedFrequency = freq;
      ctx.frequencyDropdownOpen = false;
      resetAmountForFrequency( ctx, freq );
    },
    toggleFrequencyDropdown( event ) {
      event.stopPropagation();
      const ctx = getContext();
      ctx.frequencyDropdownOpen = ! ctx.frequencyDropdownOpen;
    },
    closeFrequencyDropdown() {
      getContext().frequencyDropdownOpen = false;
    },
    selectRecurringFrequency( event ) {
      event.stopPropagation();
      const ctx = getContext();
      const freq = ctx.frequency;
      ctx.selectedFrequency = freq;
      ctx.frequencyDropdownOpen = false;
      resetAmountForFrequency( ctx, freq );
    },
    selectAmount() {
      const ctx = getContext();
      ctx.selectedAmount = ctx.amount;
      ctx.isCustomAmount = false;
      ctx.customAmountValue = '';
    },
    toggleCustomAmount() {
      const ctx = getContext();
      ctx.isCustomAmount = true;
      ctx.selectedAmount = 0;
    },
    updateCustomAmount( event ) {
      const ctx = getContext();
      ctx.customAmountValue = event.target.value;
    },
    blurCustomAmount() {
      const ctx = getContext();
      if (
        ! ctx.customAmountValue ||
        parseFloat( ctx.customAmountValue ) <= 0
      ) {
        ctx.isCustomAmount = false;
        ctx.customAmountValue = '';
        const amounts = getAmountsForFrequency( ctx, ctx.selectedFrequency );
        const defaultAmt = ctx.defaultAmounts?.[ ctx.selectedFrequency ];
        ctx.selectedAmount = defaultAmt ?? amounts[ 0 ] ?? 0;
      }
    },
    nextStep() {
      const ctx = getContext();
      if ( ctx.leavingStep ) {
        return;
      }

      if ( ctx.currentStep === 1 ) {
        const amount = getEffectiveAmount( ctx );
        const minimum = ctx.settings.minimumAmount || 0;
        if ( amount < minimum ) {
          return;
        }

        if ( ctx.tributeChecked ) {
          ctx.honoreeNameError = ! ctx.honoreeName.trim();
          if ( ctx.notifyEnabled ) {
            ctx.notifyNameError = ! ctx.notifyName.trim();
            ctx.notifyEmailError =
              ctx.notifyMethod === 'email' &&
              ( ! ctx.notifyEmail ||
                ! /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( ctx.notifyEmail ) );
          }
          if (
            ctx.honoreeNameError ||
            ctx.notifyNameError ||
            ctx.notifyEmailError
          ) {
            const { ref } = getElement();
            const form = ref?.closest(
              '[data-wp-interactive="mission-donation-platform/donation-form"]'
            );
            form?.querySelector( '[aria-invalid="true"]' )?.focus();
            return;
          }
        }
      }

      if ( ctx.currentStep === 2 && ctx.hasCustomFields ) {
        if ( ! validateCustomFields( ctx ) ) {
          const { ref } = getElement();
          const form = ref?.closest(
            '[data-wp-interactive="mission-donation-platform/donation-form"]'
          );
          form?.querySelector( '[aria-invalid="true"]' )?.focus();
          return;
        }
      }

      const { ref } = getElement();
      const oldStep = ctx.currentStep;
      ctx.stepDirection = 'forward';
      ctx.leavingStep = oldStep;
      ctx.currentStep = oldStep + 1;

      setTimeout( () => {
        ctx.leavingStep = 0;
        focusStepHeading( ref );
      }, 300 );
    },
    prevStep() {
      const ctx = getContext();
      if ( ctx.leavingStep ) {
        return;
      }

      const { ref } = getElement();
      const oldStep = ctx.currentStep;
      ctx.stepDirection = 'back';
      ctx.leavingStep = oldStep;
      ctx.currentStep = oldStep - 1;

      setTimeout( () => {
        ctx.leavingStep = 0;
        focusStepHeading( ref );
      }, 300 );
    },
    toggleFeeRecovery() {
      const ctx = getContext();
      ctx.feeRecoveryChecked = ! ctx.feeRecoveryChecked;
      ctx.showFeeDetails = false;
    },
    toggleFeeDetails() {
      const ctx = getContext();
      ctx.showFeeDetails = ! ctx.showFeeDetails;
    },
    toggleTipMenu( event ) {
      if ( ! isTrustedEvent( event ) ) {
        return;
      }
      event.stopPropagation();
      const ctx = getContext();
      if ( ! ctx.tipMenuOpen ) {
        ctx.tipMenuOpen = true;

        // Position menu so the active option aligns over the trigger value.
        const { ref } = getElement();
        const wrap = ref?.closest( '.mission-df-tip-trigger-wrap' );
        const menu = wrap?.querySelector( '.mission-df-tip-menu' );
        const triggerValue = wrap?.querySelector(
          '.mission-df-tip-trigger-value'
        );
        if ( menu && triggerValue ) {
          const wrapRect = wrap.getBoundingClientRect();
          const valueRect = triggerValue.getBoundingClientRect();
          const valueCenterY =
            valueRect.top + valueRect.height / 2 - wrapRect.top;

          const activeOpt =
            menu.querySelector( '.mission-df-tip-option.active' ) ||
            menu.querySelector( '.mission-df-tip-option' );
          const options = Array.from(
            menu.querySelectorAll( '.mission-df-tip-option' )
          );
          const activeIndex = Math.max( 0, options.indexOf( activeOpt ) );
          const optionHeight = 37;
          const activeCenterY = activeIndex * optionHeight + optionHeight / 2;

          menu.style.top = `${ valueCenterY - activeCenterY }px`;
        }
      } else {
        ctx.tipMenuOpen = false;
      }
    },
    closeTipMenu() {
      getContext().tipMenuOpen = false;
    },
    selectTipPercent( event ) {
      if ( ! isTrustedEvent( event ) ) {
        return;
      }
      event.stopPropagation();
      const ctx = getContext();
      ctx.selectedTipPercent = ctx.tipPercent;
      ctx.isCustomTip = false;
      ctx.customTipAmount = 0;
      ctx.tipMenuOpen = false;
    },
    selectCustomTip( event ) {
      if ( ! isTrustedEvent( event ) ) {
        return;
      }
      event.stopPropagation();
      const ctx = getContext();
      ctx.isCustomTip = true;
      const amount = getEffectiveAmount( ctx );
      ctx.customTipAmount = calculateTip( amount, 15, ctx.settings.currency );
      ctx.selectedTipPercent = 0;
      ctx.tipMenuOpen = false;
    },
    updateCustomTipAmount( event ) {
      if ( ! isTrustedEvent( event ) ) {
        // Undo a scripted write so the field shows the tip actually charged.
        event.target.value = callbacks.customTipDisplayValue();
        return;
      }
      const ctx = getContext();
      const value = parseFloat( event.target.value ) || 0;
      ctx.customTipInput = event.target.value;
      ctx.customTipAmount = majorToMinor(
        value,
        ctx.settings.currency || 'USD'
      );
    },
    formatCustomTip() {
      getContext().customTipInput = null;
    },
    tipCustomUp( event ) {
      if ( ! isTrustedEvent( event ) ) {
        return;
      }
      const ctx = getContext();
      ctx.customTipAmount += 100;
    },
    tipCustomDown( event ) {
      if ( ! isTrustedEvent( event ) ) {
        return;
      }
      const ctx = getContext();
      ctx.customTipAmount = Math.max( 0, ctx.customTipAmount - 100 );
    },
    toggleTribute() {
      const ctx = getContext();
      ctx.tributeChecked = ! ctx.tributeChecked;
    },
    updateHonoreeName( event ) {
      const ctx = getContext();
      ctx.honoreeName = event.target.value;
      ctx.honoreeNameError = false;
    },
    updateHonoreeEmail( event ) {
      getContext().honoreeEmail = event.target.value;
    },
    selectTributeType( event ) {
      getContext().tributeType = event.target.value;
    },
    toggleNotify() {
      const ctx = getContext();
      if ( ctx.notifyEnabled ) {
        ctx.notifyName = '';
        ctx.notifyEmail = '';
        ctx.tributeMessage = '';
        ctx.notifyNameError = false;
        ctx.notifyEmailError = false;
      }
      ctx.notifyEnabled = ! ctx.notifyEnabled;
    },
    updateNotifyName( event ) {
      const ctx = getContext();
      ctx.notifyName = event.target.value;
      ctx.notifyNameError = false;
    },
    updateNotifyEmail( event ) {
      const ctx = getContext();
      ctx.notifyEmail = event.target.value;
      ctx.notifyEmailError = false;
    },
    selectNotifyMethod() {
      const ctx = getContext();
      ctx.notifyMethod = ctx.method;
    },
    updateNotifyCountry( event ) {
      getContext().notifyCountry = event.target.value;
    },
    updateNotifyAddress( event ) {
      getContext().notifyAddress = event.target.value;
    },
    updateNotifyCity( event ) {
      getContext().notifyCity = event.target.value;
    },
    updateNotifyState( event ) {
      getContext().notifyState = event.target.value;
    },
    updateNotifyZip( event ) {
      getContext().notifyZip = event.target.value;
    },
    updateTributeMessage( event ) {
      getContext().tributeMessage = event.target.value;
    },
    toggleAnonymous() {
      const ctx = getContext();
      ctx.isAnonymous = ! ctx.isAnonymous;
    },
    updateFirstName( event ) {
      const ctx = getContext();
      ctx.firstName = event.target.value;
      ctx.firstNameError = false;
    },
    updateLastName( event ) {
      const ctx = getContext();
      ctx.lastName = event.target.value;
      ctx.lastNameError = false;
    },
    updateEmail( event ) {
      const ctx = getContext();
      ctx.email = event.target.value;
      ctx.emailError = false;
    },
    updatePhone( event ) {
      const ctx = getContext();
      ctx.phone = event.target.value;
      ctx.phoneError = false;
    },
    updateComment( event ) {
      getContext().comment = event.target.value;
    },
    toggleComment() {
      const ctx = getContext();
      ctx.commentChecked = ! ctx.commentChecked;
    },
    updateCustomField( event ) {
      const ctx = getContext();
      const fieldId = ctx.fieldId;
      if ( ! ctx.customFieldValues ) {
        ctx.customFieldValues = {};
      }
      if ( event.target.type === 'checkbox' ) {
        ctx.customFieldValues[ fieldId ] = event.target.checked;
      } else {
        ctx.customFieldValues[ fieldId ] = event.target.value;
      }
      if ( ctx.customFieldErrors?.[ fieldId ] ) {
        const errors = { ...ctx.customFieldErrors };
        delete errors[ fieldId ];
        ctx.customFieldErrors = errors;
      }
    },
    toggleMultiselectDropdown( event ) {
      event.stopPropagation();
      const ctx = getContext();
      const fieldId = ctx.fieldId;
      ctx.openMultiselectId = ctx.openMultiselectId === fieldId ? '' : fieldId;
    },
    closeMultiselectDropdown() {
      getContext().openMultiselectId = '';
    },
    toggleMultiselectOption( event ) {
      event.stopPropagation();
      const ctx = getContext();
      const fieldId = ctx.fieldId;
      const optionValue = ctx.optionValue;
      if ( ! ctx.customFieldValues ) {
        ctx.customFieldValues = {};
      }
      const current = ctx.customFieldValues[ fieldId ] || [];
      if ( current.includes( optionValue ) ) {
        ctx.customFieldValues[ fieldId ] = current.filter(
          ( v ) => v !== optionValue
        );
      } else {
        ctx.customFieldValues[ fieldId ] = [ ...current, optionValue ];
      }
      if ( ctx.customFieldErrors?.[ fieldId ] ) {
        const errors = { ...ctx.customFieldErrors };
        delete errors[ fieldId ];
        ctx.customFieldErrors = errors;
      }
    },
    dismissError() {
      getContext().paymentError = '';
    },
    *submit() {
      const ctx = getContext();
      // eslint-disable-next-line @wordpress/no-unused-vars-before-return -- getElement() must be called synchronously at action start.
      const formRoot = getFormRoot( getElement().ref );
      // eslint-disable-next-line @wordpress/no-unused-vars-before-return -- derived from the root captured above.
      const stripeState = getStripeState( formRoot );

      if ( ctx.isSubmitting ) {
        return;
      }

      ctx.isSubmitting = true;
      ctx.paymentError = '';

      try {
        if ( ! stripeState?.elements ) {
          ctx.paymentError = t(
            ctx,
            'elementNotLoaded',
            'Payment element not loaded. Please refresh the page.'
          );
          focusPaymentError( getElement().ref );
          return;
        }

        if ( ! ctx.settings.collectAddress ) {
          ctx.firstNameError = ! ctx.firstName;
          ctx.lastNameError = ! ctx.lastName;
        }
        ctx.emailError =
          ! ctx.email || ! /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( ctx.email );
        if ( ctx.settings.phoneRequired ) {
          ctx.phoneError = ! ctx.phone?.trim();
        }

        const { error: submitError } = yield withDeadline(
          stripeState.elements.submit(),
          PRE_CHARGE_DEADLINE_MS,
          PRE_CHARGE_TIMEOUT_MESSAGE
        );
        const hasOwnErrors =
          ctx.firstNameError ||
          ctx.lastNameError ||
          ctx.emailError ||
          ctx.phoneError;

        if ( hasOwnErrors || submitError ) {
          if ( hasOwnErrors ) {
            formRoot?.querySelector( '[aria-invalid="true"]' )?.focus();
          }
          return;
        }

        const donationAmount = getEffectiveAmount( ctx );
        const { tipAmount, feeMode, tipHidden } = resolveSubmitTip(
          ctx,
          formRoot,
          donationAmount
        );
        const { rate, fixed } = getFeeParams( ctx );
        const platformRate = getPlatformRate( ctx );
        const feeAmount = ctx.feeRecoveryChecked
          ? calculateFee(
              donationAmount,
              rate,
              fixed,
              platformRate,
              ctx.settings.currency
            )
          : 0;

        const isRecurring = ctx.selectedFrequency !== 'one_time';
        const createEndpoint = isRecurring
          ? 'donations/create-subscription'
          : 'donations/create-payment-intent';

        if ( tipHidden ) {
          // Keep the Elements amount in step with the tip-less charge.
          stripeState.elements.update( { amount: donationAmount + feeAmount } );
        }

        // Step 2: Create PaymentIntent (one-time) or Subscription (recurring).
        const intentResponse = yield withDeadline(
          fetch( `${ ctx.restUrl }${ createEndpoint }`, {
            method: 'POST',
            headers: {
              'Content-Type': 'application/json',
              'X-WP-Nonce': ctx.restNonce,
            },
            body: JSON.stringify( {
              donation_amount: donationAmount + feeAmount,
              tip_amount: tipAmount,
              fee_amount: feeAmount,
              fee_mode: feeMode,
              tip_hidden: tipHidden,
              page_url: window.location.href,
              donor_email: ctx.email,
              donor_first_name: ctx.firstName,
              donor_last_name: ctx.lastName,
              frequency: ctx.selectedFrequency,
              campaign_id: ctx.campaignId || 0,
              fundraiser_id: ctx.fundraiserId || 0,
              team_id: ctx.teamId || 0,
              source_post_id: ctx.sourcePostId || 0,
              form_id: ctx.formId || '',
              stripe_account_id: ctx.stripeAccountId || '',
              is_anonymous: ctx.isAnonymous,
              tribute_type: ctx.tributeChecked ? ctx.tributeType : '',
              honoree_name: ctx.tributeChecked ? ctx.honoreeName : '',
              notify_name:
                ctx.tributeChecked && ctx.notifyEnabled ? ctx.notifyName : '',
              notify_email:
                ctx.tributeChecked &&
                ctx.notifyEnabled &&
                ctx.notifyMethod === 'email'
                  ? ctx.notifyEmail
                  : '',
              notify_method:
                ctx.tributeChecked && ctx.notifyEnabled ? ctx.notifyMethod : '',
              notify_address_1:
                ctx.tributeChecked &&
                ctx.notifyEnabled &&
                ctx.notifyMethod === 'mail'
                  ? ctx.notifyAddress
                  : '',
              notify_city:
                ctx.tributeChecked &&
                ctx.notifyEnabled &&
                ctx.notifyMethod === 'mail'
                  ? ctx.notifyCity
                  : '',
              notify_state:
                ctx.tributeChecked &&
                ctx.notifyEnabled &&
                ctx.notifyMethod === 'mail'
                  ? ctx.notifyState
                  : '',
              notify_zip:
                ctx.tributeChecked &&
                ctx.notifyEnabled &&
                ctx.notifyMethod === 'mail'
                  ? ctx.notifyZip
                  : '',
              notify_country:
                ctx.tributeChecked &&
                ctx.notifyEnabled &&
                ctx.notifyMethod === 'mail'
                  ? ctx.notifyCountry
                  : '',
              message:
                ctx.tributeChecked && ctx.notifyEnabled
                  ? ctx.tributeMessage
                  : '',
              phone: ctx.phone || '',
              comment: ctx.comment || '',
              address_1: ctx.addressLine1 || '',
              address_2: ctx.addressLine2 || '',
              city: ctx.addressCity || '',
              state: ctx.addressState || '',
              zip: ctx.addressZip || '',
              country: ctx.addressCountry || '',
              custom_fields: ctx.hasCustomFields ? ctx.customFieldValues : {},
              custom_fields_config: ctx.hasCustomFields ? ctx.customFields : [],
            } ),
          } ),
          PRE_CHARGE_DEADLINE_MS,
          PRE_CHARGE_TIMEOUT_MESSAGE
        );

        const intentData = yield withDeadline(
          intentResponse.json(),
          PRE_CHARGE_DEADLINE_MS,
          PRE_CHARGE_TIMEOUT_MESSAGE
        );

        if ( ! intentResponse.ok || ! intentData.client_secret ) {
          ctx.paymentError =
            intentData.message ||
            t(
              ctx,
              'paymentCreateFailed',
              'Failed to create payment. Please try again.'
            );
          focusPaymentError( getElement().ref );
          return;
        }

        // Step 3: Confirm payment (works identically for subscriptions —
        // the first invoice's PaymentIntent is a regular PaymentIntent).
        // No hard deadline here: a 3D Secure challenge can keep this
        // promise pending for as long as the donor takes. Instead, surface
        // a notice if it runs long so the donor is never left with a bare
        // spinner and no guidance.
        const slowNoticeTimer = setTimeout(
          withScope( () => {
            ctx.confirmTakingLong = true;
          } ),
          CONFIRM_SLOW_NOTICE_MS
        );
        let confirmResult;
        try {
          confirmResult = yield stripeState.stripe.confirmPayment( {
            elements: stripeState.elements,
            clientSecret: intentData.client_secret,
            confirmParams: {
              payment_method_data: {
                billing_details: {
                  ...( ! ctx.settings.collectAddress && {
                    name: `${ ctx.firstName } ${ ctx.lastName }`,
                  } ),
                  email: ctx.email,
                },
              },
              return_url: window.location.href,
            },
            redirect: 'if_required',
          } );
        } finally {
          clearTimeout( slowNoticeTimer );
          ctx.confirmTakingLong = false;
        }

        if ( confirmResult.error ) {
          ctx.paymentError = confirmResult.error.message;
          focusPaymentError( getElement().ref );
          return;
        }

        // On 202 (still processing) the webhook completes the transaction;
        // success UI shows either way since Stripe.js already confirmed.
        const confirmEndpoint = isRecurring
          ? 'donations/confirm-subscription'
          : 'donations/confirm';
        const confirmBody = {
          transaction_id: intentData.transaction_id,
          payment_intent_id: paymentIntentIdFrom( intentData.client_secret ),
        };

        if ( isRecurring ) {
          confirmBody.subscription_id = intentData.subscription_id;
        }

        // The donor is charged at this point, so a slow or failed record
        // call must never surface as an error or block the success UI.
        // The payment_intent.succeeded webhook and PaymentIntentVerifier
        // reconcile the transaction server-side.
        try {
          const confirmResponse = yield withDeadline(
            fetch( `${ ctx.restUrl }${ confirmEndpoint }`, {
              method: 'POST',
              headers: {
                'Content-Type': 'application/json',
                'X-WP-Nonce': ctx.restNonce,
              },
              body: JSON.stringify( confirmBody ),
            } ),
            RECORD_DONATION_DEADLINE_MS,
            'confirm request timed out'
          );

          if ( ! confirmResponse.ok && confirmResponse.status !== 202 ) {
            // eslint-disable-next-line no-console
            console.error(
              'Mission: Unexpected confirm response',
              confirmResponse.status
            );
          }
        } catch ( confirmErr ) {
          // eslint-disable-next-line no-console
          console.error( 'Mission: Failed to record confirmation', confirmErr );
        }

        if (
          ctx.confirmationType === 'redirect' &&
          ctx.confirmationRedirectUrl
        ) {
          window.location.href = ctx.confirmationRedirectUrl;
          return;
        }

        ctx.paymentSuccess = true;

        const { ref } = getElement();
        const container = ref?.closest(
          '[data-wp-interactive="mission-donation-platform/donation-form"]'
        );
        if ( container ) {
          container.scrollIntoView( { behavior: 'smooth', block: 'start' } );
        }
      } catch ( err ) {
        ctx.paymentError =
          err.message ||
          t(
            ctx,
            'unexpectedError',
            'An unexpected error occurred. Please try again.'
          );
      } finally {
        ctx.isSubmitting = false;
      }
    },
  },
  callbacks: {
    isStep1Active() {
      return getContext().currentStep === 1;
    },
    isStep1Leaving() {
      return getContext().leavingStep === 1;
    },
    isCustomFieldsStepActive() {
      const ctx = getContext();
      return ctx.hasCustomFields && ctx.currentStep === 2;
    },
    isCustomFieldsStepLeaving() {
      const ctx = getContext();
      return ctx.hasCustomFields && ctx.leavingStep === 2;
    },
    isPaymentStepActive() {
      return getContext().currentStep === getPaymentStep( getContext() );
    },
    isPaymentStepLeaving() {
      return getContext().leavingStep === getPaymentStep( getContext() );
    },
    isSlideBack() {
      return getContext().stepDirection === 'back';
    },
    isProgressDot1Active() {
      return getContext().currentStep === 1;
    },
    isProgressDot1Complete() {
      return getContext().currentStep > 1;
    },
    isProgressLine1Complete() {
      return getContext().currentStep > 1;
    },
    isProgressDot2Active() {
      return getContext().currentStep === 2;
    },
    isProgressDot2Complete() {
      return getContext().currentStep > 2;
    },
    isProgressLine2Complete() {
      return getContext().currentStep > 2;
    },
    isProgressDot3Active() {
      const ctx = getContext();
      return ctx.currentStep === getPaymentStep( ctx );
    },
    isMultiselectOptionSelected() {
      const ctx = getContext();
      const values = ctx.customFieldValues?.[ ctx.fieldId ] || [];
      return values.includes( ctx.optionValue );
    },
    multiselectLabel() {
      const ctx = getContext();
      const values = ctx.customFieldValues?.[ ctx.fieldId ] || [];
      if ( values.length === 0 ) {
        return t( ctx, 'selectOptions', 'Select options' );
      }
      return values.join( ', ' );
    },
    isSelectedFrequency() {
      const ctx = getContext();
      return ctx.selectedFrequency === ctx.frequency;
    },
    selectedFrequencyLabel() {
      const ctx = getContext();
      return (
        ctx.frequencyLabels[ ctx.selectedFrequency ] || ctx.selectedFrequency
      );
    },
    isSelectedAmount() {
      const ctx = getContext();
      return ! ctx.isCustomAmount && ctx.selectedAmount === ctx.amount;
    },
    tipTriggerLabel() {
      const ctx = getContext();
      if ( ctx.isCustomTip ) {
        const amount = getEffectiveAmount( ctx );
        if ( amount <= 0 || ctx.customTipAmount <= 0 ) {
          return '0%';
        }
        const pct = ( ctx.customTipAmount / amount ) * 100;
        const label =
          pct === Math.floor( pct ) ? `${ pct }%` : `${ pct.toFixed( 1 ) }%`;
        return label;
      }
      return ctx.selectedTipPercent ? `${ ctx.selectedTipPercent }%` : '0%';
    },
    isTipOptionActive() {
      const ctx = getContext();
      return ! ctx.isCustomTip && ctx.selectedTipPercent === ctx.tipPercent;
    },
    customTipDisplayValue() {
      const ctx = getContext();
      return amountFieldValue(
        ctx.customTipInput,
        ctx.customTipAmount,
        ctx.settings.currency || 'USD'
      );
    },
    notifyLinkLabel() {
      const ctx = getContext();
      return ctx.notifyEnabled
        ? '\u2212 ' + t( ctx, 'removeNotification', 'Remove notification' )
        : t( ctx, 'notifySomeone', 'Notify someone of this tribute' );
    },
    formattedPresetAmount() {
      const ctx = getContext();
      return formatAmount( ctx.amount, ctx.settings.currency );
    },
    amountDescription() {
      const ctx = getContext();
      const descs = ctx.amountDescriptions?.[ ctx.selectedFrequency ];
      return descs?.[ String( ctx.amount ) ] || '';
    },
    formattedMinimumAmount() {
      const ctx = getContext();
      return formatAmount(
        ctx.settings.minimumAmount || 0,
        ctx.settings.currency
      );
    },
    formattedDonationAmount() {
      const ctx = getContext();
      return formatAmount( getEffectiveAmount( ctx ), ctx.settings.currency );
    },
    formattedAmountWithFrequency() {
      const ctx = getContext();
      return formatAmount( getEffectiveAmount( ctx ), ctx.settings.currency, {
        stripZeroCents: true,
      } );
    },
    frequencySuffix() {
      const ctx = getContext();
      const suffixes = ctx.i18n?.suffixes || {
        weekly: '/wk',
        monthly: '/mo',
        quarterly: '/qtr',
        annually: '/yr',
      };
      return suffixes[ ctx.selectedFrequency ] || '';
    },
    formattedFeeAmount() {
      const ctx = getContext();
      const amount = getEffectiveAmount( ctx );
      const { rate, fixed } = getFeeParams( ctx );
      return formatAmount(
        calculateFee(
          amount,
          rate,
          fixed,
          getPlatformRate( ctx ),
          ctx.settings.currency
        ),
        ctx.settings.currency
      );
    },
    formattedTipAmount() {
      const ctx = getContext();
      const amount = getEffectiveAmount( ctx );
      return formatAmount( getTipAmount( ctx, amount ), ctx.settings.currency );
    },
    formattedTotalAmount() {
      const ctx = getContext();
      const amount = getEffectiveAmount( ctx );
      let total = amount;
      if ( ctx.feeRecoveryChecked ) {
        const { rate, fixed } = getFeeParams( ctx );
        total += calculateFee(
          amount,
          rate,
          fixed,
          getPlatformRate( ctx ),
          ctx.settings.currency
        );
      }
      total += getTipAmount( ctx, amount );
      return formatAmount( total, ctx.settings.currency );
    },
    focusComment() {
      const ctx = getContext();
      if ( ctx.commentChecked ) {
        const { ref } = getElement();
        if ( ref && ref.tagName === 'TEXTAREA' ) {
          ref.focus();
        }
      }
    },
    focusCustomInput() {
      const ctx = getContext();
      if ( ctx.isCustomAmount ) {
        const { ref } = getElement();
        if ( ref && ref.tagName === 'INPUT' ) {
          ref.focus();
        }
      }
    },
    watchTipVisibility() {
      const ctx = getContext();
      // Read before any early return so the watcher re-runs on step changes.
      void ctx.currentStep;
      const { ref } = getElement();
      const root = getFormRoot( ref );
      if ( ! root ) {
        return;
      }
      const active = ctx.currentStep === getPaymentStep( ctx );
      const existing = tipWatchByForm.get( root );
      if ( active && ! existing ) {
        tipWatchByForm.set(
          root,
          watchTipVisibility( ref, root, {
            ...TIP_GUARD_OPTS,
            // A tip the donor can't see is never charged; keep the total honest.
            onChange: ( hidden ) => hidden && zeroTip( ctx ),
          } )
        );
      } else if ( ! active && existing ) {
        existing.stop();
        tipWatchByForm.delete( root );
      }
    },
    *mountPaymentElement() {
      const ctx = getContext();
      const { ref } = getElement();

      if ( ! ctx.stripePublishableKey || ! ref ) {
        return;
      }

      if ( ! window.Stripe ) {
        ctx.paymentError = t(
          ctx,
          'paymentUnavailable',
          'Payment system unavailable. Please refresh and try again.'
        );
        return;
      }

      const configData = yield getPaymentConfig( ctx.restUrl );

      if ( ! configData ) {
        ctx.paymentError = t(
          ctx,
          'paymentInitFailed',
          'Payment processing is not available right now. Please try again later.'
        );
        return;
      }

      if ( ! configData.connected_account_id ) {
        ctx.paymentError = t(
          ctx,
          'stripeDisconnected',
          'Payment processing is not available. The site owner needs to reconnect Stripe in the Mission settings.'
        );
        return;
      }

      const stripeState = getStripeState( ref );

      stripeState.stripe = window.Stripe( ctx.stripePublishableKey, {
        stripeAccount: configData.connected_account_id,
        locale: ctx.locale || 'auto',
      } );

      const amount = getEffectiveAmount( ctx );
      const tip = calculateTip(
        amount,
        ctx.selectedTipPercent,
        ctx.settings.currency
      );
      const { rate: feeRate, fixed: feeFixed } = getFeeParams( ctx );
      const fee = ctx.feeRecoveryChecked
        ? calculateFee(
            amount,
            feeRate,
            feeFixed,
            getPlatformRate( ctx ),
            ctx.settings.currency
          )
        : 0;

      stripeState.appearance = buildAppearance(
        ctx.primaryColor,
        ctx.stripeAppearance || {}
      );

      stripeState.elements = stripeState.stripe.elements(
        buildElementsOptions( {
          amount: amount + fee + tip,
          currency: ctx.settings.currency,
          appearance: stripeState.appearance,
        } )
      );

      const paymentElement = stripeState.elements.create(
        'payment',
        buildPaymentElementOptions( {
          address: ctx.settings.collectAddress ? 'never' : 'auto',
        } )
      );

      paymentElement.mount( ref );

      if ( ctx.settings.collectAddress ) {
        const addressContainer = document.getElementById(
          ref.id.replace( 'payment-element', 'address-element' )
        );
        if ( addressContainer ) {
          const addressElement = stripeState.elements.create( 'address', {
            mode: 'billing',
            display: { name: 'split' },
          } );
          addressElement.mount( addressContainer );

          addressElement.on( 'change', ( event ) => {
            if ( event.value ) {
              ctx.firstName = event.value.firstName || '';
              ctx.lastName = event.value.lastName || '';
              const addr = event.value.address || {};
              ctx.addressLine1 = addr.line1 || '';
              ctx.addressLine2 = addr.line2 || '';
              ctx.addressCity = addr.city || '';
              ctx.addressState = addr.state || '';
              ctx.addressZip = addr.postal_code || '';
              ctx.addressCountry = addr.country || '';
            }
          } );
        }
      }

      paymentElement.on( 'change', ( event ) => {
        ctx.paymentError = event.error ? event.error.message : '';
      } );
    },
    watchAmounts() {
      const ctx = getContext();
      // Read reactive properties before any early return so the
      // Interactivity API tracks them as dependencies of this watcher.
      void ctx.selectedFrequency;
      void ctx.selectedAmount;
      void ctx.customAmount;
      void ctx.selectedTipPercent;
      void ctx.feeRecoveryChecked;
      void ctx.isCustomTip;
      void ctx.customTipAmount;

      const container = getElement().ref;
      const stripeState = getStripeState( container );

      if ( ! stripeState?.elements ) {
        return;
      }
      const amount = getEffectiveAmount( ctx );
      const tip = getTipAmount( ctx, amount );
      const { rate: feeRate, fixed: feeFixed } = getFeeParams( ctx );
      const fee = ctx.feeRecoveryChecked
        ? calculateFee(
            amount,
            feeRate,
            feeFixed,
            getPlatformRate( ctx ),
            ctx.settings.currency
          )
        : 0;
      const total = amount + fee + tip;
      const isRecurring = ctx.selectedFrequency !== 'one_time';

      // Recreate Elements when switching between one-time and recurring
      // because setupFutureUsage can only be set at creation time.
      if ( isRecurring !== stripeState.isRecurring ) {
        stripeState.isRecurring = isRecurring;
        if ( container && total > 0 ) {
          stripeState.elements = stripeState.stripe.elements(
            buildElementsOptions( {
              amount: total,
              currency: ctx.settings.currency,
              appearance: stripeState.appearance,
              recurring: isRecurring,
            } )
          );
          const paymentElement = stripeState.elements.create(
            'payment',
            buildPaymentElementOptions( {
              address: ctx.settings.collectAddress ? 'never' : 'auto',
            } )
          );
          container.replaceChildren();
          paymentElement.mount( container );

          paymentElement.on( 'change', ( event ) => {
            ctx.paymentError = event.error ? event.error.message : '';
          } );

          // Recreate Address Element if address collection is enabled,
          // since it belongs to the old Elements instance.
          if ( ctx.settings.collectAddress ) {
            const addressContainer = document.getElementById(
              container.id.replace( 'payment-element', 'address-element' )
            );
            if ( addressContainer ) {
              const addressElement = stripeState.elements.create( 'address', {
                mode: 'billing',
                display: { name: 'split' },
              } );
              addressContainer.replaceChildren();
              addressElement.mount( addressContainer );

              addressElement.on( 'change', ( event ) => {
                if ( event.value ) {
                  ctx.firstName = event.value.firstName || '';
                  ctx.lastName = event.value.lastName || '';
                  const addr = event.value.address || {};
                  ctx.addressLine1 = addr.line1 || '';
                  ctx.addressLine2 = addr.line2 || '';
                  ctx.addressCity = addr.city || '';
                  ctx.addressState = addr.state || '';
                  ctx.addressZip = addr.postal_code || '';
                  ctx.addressCountry = addr.country || '';
                }
              } );
            }
          }
        }
      } else if ( total > 0 ) {
        stripeState.elements.update( { amount: total } );
      }
    },
  },
} );
