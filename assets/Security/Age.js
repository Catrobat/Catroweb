/**
 * Age in calendar years on the UTC date, as the server counts it: a year is complete on the
 * birthday, not after an average of 365.25 days.
 *
 * @param {string} dateOfBirth - the value of a date input (YYYY-MM-DD)
 */
export function ageFromDateOfBirth(dateOfBirth, now = new Date()) {
  const birth = new Date(dateOfBirth) // a date without a time is parsed as UTC
  const years = now.getUTCFullYear() - birth.getUTCFullYear()
  const months = now.getUTCMonth() - birth.getUTCMonth()
  const beforeBirthday = months < 0 || (months === 0 && now.getUTCDate() < birth.getUTCDate())

  return beforeBirthday ? years - 1 : years
}
