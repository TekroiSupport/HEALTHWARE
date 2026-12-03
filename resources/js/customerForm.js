/**
 * Empty customer creation request fields, prefilled from the account.
 */
export function customerFields(defaults = {}) {
    return {
        gstin: defaults.gstin ?? '',
        pan: defaults.pan ?? '',
        pay_terms_code: null,
        bill_street: defaults.bill_street ?? '',
        bill_city: defaults.bill_city ?? '',
        bill_pin: defaults.bill_pin ?? '',
        bill_state: defaults.bill_state ?? '',
        ship_same: true,
        ship_street: '',
        ship_city: '',
        ship_pin: '',
        ship_state: '',
        gst_file: null,
        pan_file: null,
    };
}
