// The page's only module: defines md-filled-text-field (no Stimulus controller here pulls it in).
import '../Components/TextField'
import { ageFromDateOfBirth } from './Age.js'

const dateOfBirth = document.getElementById('date-of-birth')
const parentSection = document.getElementById('parent-email-section')

function updateParentSection() {
  if (!dateOfBirth || !parentSection) return
  const dob = dateOfBirth.value
  parentSection.style.display = dob && ageFromDateOfBirth(dob) < 14 ? '' : 'none'
}

dateOfBirth?.addEventListener('change', updateParentSection)
window.addEventListener('pageshow', updateParentSection)
updateParentSection()
