/**
 * The address a link to the sign-in screen names in `?email=`, so the field arrives filled in (an
 * installer hands the first member such a link). Only a well-formed single value is taken.
 */
export function loginEmailFromQuery(search: string): string {
    const values = new URLSearchParams(search).getAll('email');
    const email = values.length === 1 ? (values[0] ?? '').trim() : '';

    return email.length <= 254 && /^[^\s@]+@[^\s@]+$/.test(email) ? email : '';
}
