/* eslint-env jest */
/**
 * Classic checkout: the Mollie Components card fields across a checkout refresh.
 *
 * The fake Mollie below keeps the state rules of the public SDK (js.mollie.com/v1):
 * - a component is "mounted" while it holds a container; unmounting it through the
 *   Mollie object first refuses a component that holds none;
 * - the component's own unmount throws "<type> is not mounted" when its iframe is gone,
 *   otherwise removes the container and drops the iframe but keeps the container;
 * - when the node a component was mounted into leaves the DOM, the SDK's mutation
 *   observer unmounts that component by itself (after about 100 ms) and logs a warning.
 */

const COMPONENT_NAMES = [
	'cardHolder',
	'cardNumber',
	'expiryDate',
	'verificationCode',
];

/* -------------------------------------------------------------------
   Fake Mollie SDK
   ---------------------------------------------------------------- */
function createFakeMollie() {
	const mounted = {};
	const created = [];
	const unmounted = {};

	function Mollie() {
		this.createComponent = ( type ) => {
			const state = {
				type,
				iframe: null,
				container: null,
				mountNode: null,
			};
			const isMounted = () => Boolean( state.container );
			const handle = {
				mount: ( selector ) => {
					if ( mounted[ type ] ) {
						throw new Error(
							`Cannot create ${ type } component because a component of the same type already exists.`
						);
					}
					const node = document.querySelector( selector );
					const container = document.createElement( 'div' );
					container.className = `mollie-component mollie-component--${ type }`;
					const iframe = document.createElement( 'iframe' );
					container.appendChild( iframe );
					node.appendChild( container );
					state.iframe = iframe;
					state.container = container;
					state.mountNode = node;
					mounted[ type ] = state;
				},
				unmount: () => {
					if ( ! isMounted() ) {
						throw new Error(
							'Tried calling unmount on a component not present in the DOM. Did you forget to call component.mount?'
						);
					}
					innerUnmount( state );
					delete mounted[ type ];
					unmounted[ type ] = ( unmounted[ type ] || 0 ) + 1;
				},
				addEventListener: () => {},
			};
			created.push( handle );
			return handle;
		};
		this.createToken = async () => ( { token: 'tkn_fake' } );
	}

	function innerUnmount( state ) {
		if ( ! state.iframe || ! state.container ) {
			throw new Error( `${ state.type } is not mounted` );
		}
		if ( state.container.parentNode !== null ) {
			state.container.parentNode.removeChild( state.container );
			state.iframe = null;
		}
	}

	/** What the SDK's mutation observer does once mounted nodes have left the DOM. */
	function observeDetachedNodes() {
		Object.keys( mounted ).forEach( ( type ) => {
			const state = mounted[ type ];
			if ( ! state.mountNode.isConnected && state.container ) {
				innerUnmount( state );
				delete mounted[ type ];
			}
		} );
	}

	return { Mollie, observeDetachedNodes, mounted, unmounted };
}

/* -------------------------------------------------------------------
   Minimal jQuery: on/off/trigger/click on elements and the document
   ---------------------------------------------------------------- */
function createFakeJQuery() {
	const registry = new Map();
	const handlersOf = ( target, event ) => {
		if ( ! registry.has( target ) ) {
			registry.set( target, {} );
		}
		const byEvent = registry.get( target );
		byEvent[ event ] = byEvent[ event ] || [];
		return byEvent[ event ];
	};

	function jQuery( target ) {
		const api = {
			on( event, selectorOrHandler, data, handler ) {
				const fn = handler || selectorOrHandler;
				handlersOf( target, event ).push( {
					fn,
					data: handler ? data : undefined,
				} );
				return api;
			},
			off( event, fn ) {
				const list = handlersOf( target, event );
				registry.get( target )[ event ] = list.filter(
					( h ) => h.fn !== fn
				);
				return api;
			},
			click( data, fn ) {
				return api.on( 'click', null, data, fn );
			},
			trigger( event ) {
				handlersOf( target, event )
					.slice()
					.forEach( ( h ) => h.fn( { data: h.data } ) );
				return api;
			},
			submit() {
				return api;
			},
			removeClass() {
				return api;
			},
			unblock() {
				return api;
			},
		};
		return api;
	}

	/**
	 * How many handlers are bound to an event on a target.
	 *
	 * @param {Element|Document} target The element the handlers are bound to.
	 * @param {string}           event  The event name.
	 * @return {number} The number of bound handlers.
	 */
	jQuery.handlerCount = ( target, event ) =>
		handlersOf( target, event ).length;

	return jQuery;
}

/* -------------------------------------------------------------------
   Checkout page
   ---------------------------------------------------------------- */
function renderPaymentSection() {
	return `
		<ul class="wc_payment_methods">
			<li class="payment_method_mollie_wc_gateway_creditcard">
				<input id="payment_method_mollie_wc_gateway_creditcard" type="radio" checked />
				<div class="mollie-components"></div>
			</li>
		</ul>`;
}

function loadScript( fakeMollie, jQuery, { isCheckoutPayPage = false } = {} ) {
	document.body.innerHTML = `<form name="checkout"><div id="payment">${ renderPaymentSection() }</div></form>`;
	window._ = {
		isEmpty: ( value ) => ! value || Object.keys( value ).length === 0,
		isFunction: ( value ) => typeof value === 'function',
	};
	window.jQuery = jQuery;
	window.Mollie = fakeMollie.Mollie;
	window.mollieComponentsSettings = {
		merchantProfileId: 'pfl_fake',
		options: {},
		isCheckoutPayPage,
		enabledGateways: [ 'creditcard' ],
		componentsSettings: { creditcard: {} },
		componentsAttributes: COMPONENT_NAMES.map( ( name ) => ( {
			name,
			label: name,
		} ) ),
		messages: { defaultErrorMessage: 'error' },
	};
	jest.isolateModules( () => {
		require( '../mollie-components' );
	} );
}

describe( 'Mollie Components on the classic checkout', () => {
	beforeEach( () => {
		jest.useFakeTimers();
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	/**
	 * Scenario: a checkout plugin re-renders the payment section between two checkout refreshes.
	 * Given the card fields are mounted after a checkout refresh,
	 *   and the payment section is replaced with fresh markup (as CheckoutWC does),
	 *   and the Mollie SDK has unmounted the detached components by itself,
	 * When WooCommerce fires `update_checkout` again,
	 * Then the handler does not throw,
	 *   and the four card fields are mounted in the new payment section.
	 */
	test( 'it_remounts_the_card_fields_when_the_payment_section_was_re_rendered @REQ-165', () => {
		const fakeMollie = createFakeMollie();
		const jQuery = createFakeJQuery();
		loadScript( fakeMollie, jQuery );

		jQuery( document ).trigger( 'update_checkout' );
		expect( Object.keys( fakeMollie.mounted ) ).toEqual( COMPONENT_NAMES );

		document.querySelector( '#payment' ).innerHTML = renderPaymentSection();
		fakeMollie.observeDetachedNodes();

		expect( () =>
			jQuery( document ).trigger( 'update_checkout' )
		).not.toThrow();

		const container = document.querySelector( '.mollie-components' );
		COMPONENT_NAMES.forEach( ( name ) => {
			expect(
				container.querySelector( `.mollie-component--${ name }` )
			).not.toBeNull();
		} );
		expect( console ).toHaveWarned();
	} );

	/**
	 * Scenario: one card field was removed from the page and the SDK unmounted it by itself.
	 * Given the four card fields are mounted after a checkout refresh,
	 *   and only the cardHolder mount node left the DOM, so the SDK unmounted cardHolder itself,
	 * When WooCommerce fires `update_checkout` again,
	 * Then the other three components are still unmounted,
	 *   and the container holds exactly one field of each type,
	 *   and a warning names cardHolder,
	 *   and the checkout form carries exactly one Components submit listener.
	 */
	test( 'it_remounts_all_card_fields_when_only_the_card_holder_refuses_to_unmount @REQ-165', () => {
		const fakeMollie = createFakeMollie();
		const jQuery = createFakeJQuery();
		loadScript( fakeMollie, jQuery );

		jQuery( document ).trigger( 'update_checkout' );
		document.querySelector( '#cardHolder' ).remove();
		fakeMollie.observeDetachedNodes();

		jQuery( document ).trigger( 'update_checkout' );

		[ 'cardNumber', 'expiryDate', 'verificationCode' ].forEach(
			( name ) => {
				expect( fakeMollie.unmounted[ name ] ).toBe( 1 );
			}
		);
		const container = document.querySelector( '.mollie-components' );
		COMPONENT_NAMES.forEach( ( name ) => {
			expect(
				container.querySelectorAll( `.mollie-component--${ name }` )
			).toHaveLength( 1 );
		} );
		expect( console ).toHaveWarned();
		expect( console.warn.mock.calls.flat().join( ' ' ) ).toContain(
			'cardHolder'
		);
		expect(
			jQuery.handlerCount(
				document.querySelector( 'form[name="checkout"]' ),
				'submit'
			)
		).toBe( 1 );
	} );

	/**
	 * Scenario: on the pay-for-order page the payment section is re-rendered between two method selections.
	 * Given the pay-for-order page with the four card fields mounted after a method selection,
	 *   and the payment section is replaced with fresh markup,
	 *   and the Mollie SDK has unmounted the detached components by itself,
	 * When WooCommerce fires `payment_method_selected` again,
	 * Then the handler does not throw,
	 *   and the four card fields are mounted in the new payment section.
	 */
	test( 'it_remounts_the_card_fields_on_the_pay_page_when_the_sdk_already_unmounted_them @REQ-165', () => {
		const fakeMollie = createFakeMollie();
		const jQuery = createFakeJQuery();
		loadScript( fakeMollie, jQuery, { isCheckoutPayPage: true } );

		jQuery( document ).trigger( 'payment_method_selected' );
		expect( Object.keys( fakeMollie.mounted ) ).toEqual( COMPONENT_NAMES );

		document.querySelector( '#payment' ).innerHTML = renderPaymentSection();
		fakeMollie.observeDetachedNodes();

		expect( () =>
			jQuery( document ).trigger( 'payment_method_selected' )
		).not.toThrow();

		const container = document.querySelector( '.mollie-components' );
		COMPONENT_NAMES.forEach( ( name ) => {
			expect(
				container.querySelector( `.mollie-component--${ name }` )
			).not.toBeNull();
		} );
		expect( console ).toHaveWarned();
	} );
} );
