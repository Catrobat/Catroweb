package org.catrobat.web.catroid;

import com.badlogic.gdx.Gdx;

import org.catrobat.catroid.content.actions.AskAction;
import org.catrobat.catroid.formulaeditor.InterpretationException;
import org.catrobat.catroid.stage.StageActivity;
import org.catrobat.catroid.stage.StageListener;
import org.teavm.jso.JSBody;
import org.teavm.jso.JSFunctor;
import org.teavm.jso.JSObject;

/** The ask brick's question in a dialog of the page. As in the app, the stage pauses until it is answered. */
public final class AskDialog {
	private static int open;

	private AskDialog() {
	}

	@JSFunctor
	interface Answer extends JSObject {
		void submit(String text);
	}

	public static void ask(AskAction action) {
		String question = "";
		try {
			if (null != action.getQuestionFormula()) {
				question = action.getQuestionFormula().interpretString(action.getScope());
			}
		} catch (InterpretationException e) {
			org.catrobat.web.android.Log.e("AskDialog", "formula interpretation in ask brick failed"); // asks without a text, as the app
		}
		action.setQuestionAsked(true);
		StageListener stage = StageActivity.stageListener;
		if (0 == open++) {
			stage.pause(); // first: it does nothing once the stage is paused
			stage.setPaused(true);
		}
		show(question, text -> Gdx.app.postRunnable(() -> {
			action.setAnswerText(text);
			if (0 == --open) {
				stage.setPaused(false);
				stage.resume();
			}
		}));
	}

	// Modal, so it is above a full screen stage. The player's input listens on the document and would swallow keys such
	// as backspace; it still gets keyup, for a key held since before the question.
	@JSBody(params = {"question", "answer"}, script = "var t = window.catrobatText || function (name, english) { return english; };"
			+ "var dialog = document.createElement('dialog'); dialog.id = 'player-ask'; dialog.dir = 'auto';"
			+ "dialog.setAttribute('closedby', 'none');" // as in the app, only an answer closes it
			+ "dialog.setAttribute('aria-label', question);"
			+ "dialog.style.cssText = 'box-sizing:border-box;width:calc(100% - 32px);max-width:420px;max-height:90dvh;margin:5dvh auto auto;padding:12px 16px;"
			+ "border:0;border-radius:12px;background:#fff;color:#1a1a1a;box-shadow:0 4px 16px rgba(0,0,0,.4);font:16px/1.4 system-ui,sans-serif';"
			+ "var form = document.createElement('form'); form.method = 'dialog';"
			+ "var title = document.createElement('strong'); title.textContent = question;"
			+ "title.style.cssText = 'display:block;margin-bottom:8px;overflow-wrap:anywhere';"
			// Side by side, so that both fit above a phone's keyboard in landscape.
			+ "var row = document.createElement('div'); row.style.cssText = 'display:flex;flex-wrap:wrap;gap:8px';"
			+ "var input = document.createElement('input'); input.autocomplete = 'off'; input.dir = 'auto';"
			+ "input.placeholder = t('brick_ask_dialog_hint', 'Enter your answer:'); input.setAttribute('aria-label', input.placeholder);"
			+ "input.style.cssText = 'box-sizing:border-box;flex:1 1 150px;min-width:0;min-height:44px;padding:0 12px;"
			+ "border:1px solid #767676;border-radius:8px;background:#fff;color:#1a1a1a;font:inherit';"
			+ "var button = document.createElement('button'); button.textContent = t('brick_ask_dialog_submit', 'Submit answer');"
			+ "button.style.cssText = 'min-height:44px;margin-inline-start:auto;padding:0 16px;border:0;border-radius:8px;"
			+ "background:#007f8f;color:#fff;font:600 16px system-ui,sans-serif;cursor:pointer';"
			+ "['keydown', 'keypress'].forEach(function (type) {"
			+ "  dialog.addEventListener(type, function (e) { e.stopPropagation(); });"
			+ "});"
			// For browsers without closedby. They let a page cancel only once in a row, so Esc is stopped before that.
			+ "dialog.addEventListener('keydown', function (e) { if (e.key === 'Escape') e.preventDefault(); });"
			+ "dialog.addEventListener('cancel', function (e) { e.preventDefault(); });"
			+ "dialog.addEventListener('close', function () { dialog.remove(); answer(input.value); });"
			+ "row.append(input, button); form.append(title, row); dialog.append(form); document.body.append(dialog);"
			+ "dialog.showModal(); input.focus();")
	private static native void show(String question, Answer answer);
}
