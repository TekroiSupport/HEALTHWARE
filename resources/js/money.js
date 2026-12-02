/**
 * Indian money as the prototype writes it: ₹18.42 Cr, ₹76.3 L, ₹24,600.
 */
export function money(value) {
    const v = Number(value) || 0;
    const fmt = (n) => n.toLocaleString('en-IN', { maximumFractionDigits: 2 });
    if (Math.abs(v) >= 1e7) return `₹${fmt(v / 1e7)} Cr`;
    if (Math.abs(v) >= 1e5) return `₹${fmt(v / 1e5)} L`;
    return `₹${Math.round(v).toLocaleString('en-IN')}`;
}
