export function ProjectCredits(programId, usersLanguage, myProgram, customTranslationApi) {
  const credits = document.getElementById('credits')

  if (!myProgram) {
    customTranslationApi.getCustomTranslationForLocale(programId, usersLanguage, setCredits)

    function setCredits(value) {
      credits.textContent = value
    }
  }
}
