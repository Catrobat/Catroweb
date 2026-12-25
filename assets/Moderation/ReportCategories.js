export const REPORT_CATEGORIES = {
  project: [
    { value: 'copyright', labelKey: 'copyright' },
    { value: 'sexual_content', labelKey: 'sexual_content' },
    { value: 'graphic_violence', labelKey: 'graphic_violence' },
    { value: 'hateful_content', labelKey: 'hateful_content' },
    { value: 'improper_rating', labelKey: 'improper_rating' },
    { value: 'spam', labelKey: 'spam' },
    { value: 'other', labelKey: 'other' },
  ],
  comment: [
    { value: 'inappropriate', labelKey: 'inappropriate' },
    { value: 'spam', labelKey: 'spam' },
    { value: 'harassment', labelKey: 'harassment' },
    { value: 'other', labelKey: 'other' },
  ],
  user: [
    { value: 'impersonation', labelKey: 'impersonation' },
    { value: 'inappropriate_profile', labelKey: 'inappropriate_profile' },
    { value: 'spam_account', labelKey: 'spam_account' },
    { value: 'harassment', labelKey: 'harassment' },
    { value: 'other', labelKey: 'other' },
  ],
  studio: [
    { value: 'inappropriate_content', labelKey: 'inappropriate_content' },
    { value: 'spam', labelKey: 'spam' },
    { value: 'copyright', labelKey: 'copyright' },
    { value: 'other', labelKey: 'other' },
  ],
}

const toPascalCase = (key) =>
  key
    .split('_')
    .map((word) => word[0].toUpperCase() + word.slice(1))
    .join('')

/**
 * Reads the note label, the "select a category" message and the category labels that
 * Moderation/ReportDialogAttributes.html.twig puts on an element as data-trans-report-*.
 */
export function reportDialogTexts(dataset) {
  const translations = {
    noteLabel: dataset.transReportNoteLabel,
    selectCategory: dataset.transReportSelectCategory,
  }

  for (const categories of Object.values(REPORT_CATEGORIES)) {
    for (const { labelKey } of categories) {
      translations[`category_${labelKey}`] = dataset[`transReportCategory${toPascalCase(labelKey)}`]
    }
  }

  return translations
}
