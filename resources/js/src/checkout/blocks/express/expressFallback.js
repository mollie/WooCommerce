/**
 * Whether the classic express buttons stand in for the Express Component. Small on purpose: the
 * classic registration reads it without loading the component.
 *   - Mollie refused Express for the account (a session parameter it does not accept): for the rest
 *     of the page, whatever the cart. The store remembers it too.
 *   - No session runs for the cart shown (refused, Mollie unreachable, the budget spent, the wallet
 *     script missing): until the cart changes, which gives Express its turn again.
 */
export const EXPRESS_UNSUPPORTED = 'express_unsupported';

let unsupported = false;
/** The price the store opened no session for: Blocks drops the express area until it changes. */
let refused = null;
let cartFingerprint = () => null;

export function markExpressUnsupported() {
	unsupported = true;
}

export function isExpressUnsupported() {
	return unsupported;
}

/**
 * @param {string} fingerprint The price no session runs for.
 */
export function refuseCart( fingerprint ) {
	refused = fingerprint;
}

/**
 * @return {string|null} The price no session runs for, if any.
 */
export function refusedCart() {
	return refused;
}

/**
 * @param {Function} read Answers the fingerprint of the cart shown; set by the Express Component.
 */
export function readCartFingerprintWith( read ) {
	cartFingerprint = read;
}

/**
 * @return {boolean} Whether the classic express buttons may show.
 */
export function expressGaveUp() {
	if ( unsupported ) {
		return true;
	}
	return refused !== null && cartFingerprint() === refused;
}
