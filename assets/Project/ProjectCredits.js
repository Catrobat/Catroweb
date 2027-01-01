import { setMultilineText } from '../Components/MultilineText.js'

export function ProjectCredits(programId, usersLanguage, myProgram, customTranslationApi) {
  const credits = document.getElementById('credits')

  if (!myProgram) {
    customTranslationApi.getCustomTranslationForLocale(programId, usersLanguage, setCredits)

    function setCredits(value) {
      setMultilineText(credits, value)
    }
  }
}
