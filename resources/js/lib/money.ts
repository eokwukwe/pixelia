/** Format an exact decimal USD amount for ordinary cent-based display. */
export function formatUsd(amount: string): string {
    if (!/^-?\d+(?:\.\d+)?$/.test(amount)) {
        throw new Error('USD amounts must be decimal strings.');
    }

    const negative = amount.startsWith('-');
    amount = negative ? amount.slice(1) : amount;
    const [whole, fraction = ''] = amount.split('.');
    let cents = BigInt(whole) * 100n + BigInt(fraction.padEnd(2, '0').slice(0, 2));

    if ((fraction[2] ?? '0') >= '5') {
        cents += 1n;
    }

    return `${negative && cents !== 0n ? '-' : ''}$${cents / 100n}.${(cents % 100n).toString().padStart(2, '0')}`;
}

/** Format exact report values without rounding away sub-cent costs. */
export function formatUsdDetailed(amount: string): string {
    if (!/^-?\d+(?:\.\d+)?$/.test(amount)) {
        throw new Error('USD amounts must be decimal strings.');
    }

    const negative = amount.startsWith('-');
    const [whole, fraction = ''] = (negative ? amount.slice(1) : amount).split('.');
    const significantFraction = fraction.replace(/0+$/, '');
    const displayedFraction = significantFraction.length < 2
        ? significantFraction.padEnd(2, '0')
        : significantFraction;
    const isZero = BigInt(whole) === 0n && /^0*$/.test(significantFraction);

    return `${negative && !isZero ? '-' : ''}$${BigInt(whole).toLocaleString('en-US')}.${displayedFraction}`;
}
