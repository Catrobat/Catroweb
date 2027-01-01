import '@material/web/textfield/filled-text-field.js'
import { ProjectEditor } from './ProjectEditor'
import { ProjectEditorModel } from './ProjectEditorModel'
import { ProjectEditorNavigation } from './ProjectEditorNavigation'
import { ProjectEditorTextField } from './ProjectEditorTextField'
import { ProjectEditorTextFieldModel } from './ProjectEditorTextFieldModel'

export function initProjectEditor(projectId, projectDescriptionCredits, languagesPromise) {
  const nameEditorTextFieldModel = new ProjectEditorTextFieldModel(
    projectId,
    'name',
    true,
    document.querySelector('#name').textContent.trim(),
  )
  new ProjectEditorTextField(nameEditorTextFieldModel)

  const descriptionEditorTextFieldModel = new ProjectEditorTextFieldModel(
    projectId,
    'description',
    projectDescriptionCredits.dataset.hasDescription === 'true',
    document.querySelector('#description').textContent.trim(),
  )
  new ProjectEditorTextField(descriptionEditorTextFieldModel)

  const creditsEditorTextFieldModel = new ProjectEditorTextFieldModel(
    projectId,
    'credits',
    projectDescriptionCredits.dataset.hasCredits === 'true',
    document.querySelector('#credits').textContent.trim(),
  )
  new ProjectEditorTextField(creditsEditorTextFieldModel)

  const projectEditorModel = new ProjectEditorModel(
    projectId,
    [nameEditorTextFieldModel, descriptionEditorTextFieldModel, creditsEditorTextFieldModel],
    languagesPromise,
  )
  const projectEditor = new ProjectEditor(projectDescriptionCredits, projectId, projectEditorModel)

  const editorNavigation = new ProjectEditorNavigation(
    projectDescriptionCredits,
    projectId,
    projectEditor,
  )
  projectEditorModel.setOnTranslationsChanged(editorNavigation.getTranslations)
  editorNavigation.setOnTranslationsLoaded(projectEditorModel.setDefinedLanguages)
  return editorNavigation
}
