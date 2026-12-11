package org.catrobat.web.java;

import java.util.AbstractQueue;
import java.util.ArrayDeque;
import java.util.Collection;
import java.util.Iterator;

/**
 * java.util.concurrent.ConcurrentLinkedQueue, which TeaVM's class library lacks (compat/Rewrite remaps it). Catroid's
 * StageListener creates a GamepadInput, which queues gamepad button changes in one. The browser runs one thread, so a
 * plain queue is enough; unlike the JVM's, its iterator fails fast when the queue changes while it iterates.
 */
public class ConcurrentLinkedQueue<E> extends AbstractQueue<E> {
	private final ArrayDeque<E> queue = new ArrayDeque<>();

	public ConcurrentLinkedQueue() {
	}

	public ConcurrentLinkedQueue(Collection<? extends E> elements) {
		addAll(elements);
	}

	@Override
	public boolean offer(E element) {
		return queue.offer(element); // null throws NullPointerException, as in ConcurrentLinkedQueue
	}

	@Override
	public E poll() {
		return queue.poll();
	}

	@Override
	public E peek() {
		return queue.peek();
	}

	@Override
	public int size() {
		return queue.size();
	}

	@Override
	public Iterator<E> iterator() {
		return queue.iterator();
	}

	@Override
	public void clear() {
		queue.clear();
	}
}
