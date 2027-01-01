package org.catrobat.web.android.graphics;

/** android.graphics.RectF for the bubble's rounded box. */
public class RectF {
	public float left;
	public float top;
	public float right;
	public float bottom;

	public RectF(float left, float top, float right, float bottom) {
		this.left = left;
		this.top = top;
		this.right = right;
		this.bottom = bottom;
	}

	/** Moves the sides inwards (outwards when negative), as Android's: the bubble's inner box inside its border. */
	public void inset(float dx, float dy) {
		left += dx;
		top += dy;
		right -= dx;
		bottom -= dy;
	}
}
