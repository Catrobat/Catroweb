package org.catrobat.web.android;

/**
 * org.billthefarmer.mididriver.MidiDriver for the browser (compat/Rewrite remaps it), behind Catroid's
 * MidiNotePlayer. The library is native Android code, so notes and drums are silent here and their bricks only wait.
 */
public final class MidiDriver {
	public interface OnMidiStartListener {
		void onMidiStart();
	}

	private static final MidiDriver INSTANCE = new MidiDriver();

	public static MidiDriver getInstance() {
		return INSTANCE;
	}

	public void setOnMidiStartListener(OnMidiStartListener listener) {
	}

	public void start() {
	}

	public int[] config() {
		return new int[0];
	}

	public boolean write(byte[] event) {
		return true;
	}

	public void stop() {
	}
}
