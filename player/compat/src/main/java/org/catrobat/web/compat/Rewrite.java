package org.catrobat.web.compat;

import org.objectweb.asm.ClassReader;
import org.objectweb.asm.ClassWriter;
import org.objectweb.asm.Opcodes;
import org.objectweb.asm.Type;
import org.objectweb.asm.commons.ClassRemapper;
import org.objectweb.asm.commons.SimpleRemapper;
import org.objectweb.asm.tree.AbstractInsnNode;
import org.objectweb.asm.tree.ClassNode;
import org.objectweb.asm.tree.FieldInsnNode;
import org.objectweb.asm.tree.InsnList;
import org.objectweb.asm.tree.InsnNode;
import org.objectweb.asm.tree.LdcInsnNode;
import org.objectweb.asm.tree.MethodInsnNode;
import org.objectweb.asm.tree.MethodNode;
import org.objectweb.asm.tree.TypeInsnNode;
import org.objectweb.asm.tree.VarInsnNode;

import java.io.FileOutputStream;
import java.io.InputStream;
import java.io.PrintStream;
import java.nio.charset.StandardCharsets;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.Enumeration;
import java.util.HashSet;
import java.util.Map;
import java.util.Set;
import java.util.zip.ZipEntry;
import java.util.zip.ZipFile;
import java.util.zip.ZipOutputStream;

/**
 * Makes Catroid's compiled engine and its libraries compile under TeaVM without touching their sources:
 * <ol>
 * <li>remaps the Android libGDX backend classes onto web stand-ins,</li>
 * <li>redirects JVM methods TeaVM lacks onto {@link WebCompat},</li>
 * <li>replaces the body of any method that still uses something missing on the web (the list TeaVM itself
 * reports) with a "not available on the web" exception.</li>
 * </ol>
 * Usage: Rewrite missing.txt in.jar out.jar
 */
public final class Rewrite {
	private static final String COMPAT = "org/catrobat/web/compat/WebCompat";

	static final Map<String, String> REMAP = Map.ofEntries(
			Map.entry("android/os/SystemClock", "org/catrobat/web/android/SystemClock"),
			Map.entry("android/util/Log", "org/catrobat/web/android/Log"),
			Map.entry("android/graphics/PointF", "org/catrobat/web/android/PointF"),
			Map.entry("android/util/SparseIntArray", "org/catrobat/web/android/SparseIntArray"),
			Map.entry("android/util/SparseArray", "org/catrobat/web/android/SparseArray"),
			Map.entry("android/os/AsyncTask", "org/catrobat/web/android/AsyncTask"),
			Map.entry("java/util/concurrent/locks/Lock", "org/catrobat/web/java/Lock"),
			Map.entry("java/util/concurrent/locks/ReentrantLock", "org/catrobat/web/java/ReentrantLock"),
			Map.entry("java/io/ObjectStreamField", "org/catrobat/web/java/ObjectStreamField"),
			Map.entry("java/io/CharConversionException", "org/catrobat/web/java/CharConversionException"),
			Map.entry("java/util/concurrent/atomic/AtomicReferenceArray", "org/catrobat/web/java/AtomicReferenceArray"),
			Map.entry("java/util/concurrent/atomic/AtomicIntegerArray", "org/catrobat/web/java/AtomicIntegerArray"),
			Map.entry("java/util/concurrent/ConcurrentLinkedQueue", "org/catrobat/web/java/ConcurrentLinkedQueue"),
			Map.entry("android/media/MediaPlayer", "org/catrobat/web/android/MediaPlayer"),
			Map.entry("android/media/MediaMetadataRetriever", "org/catrobat/web/android/MediaMetadataRetriever"),
			Map.entry("android/hardware/SensorManager", "org/catrobat/web/android/SensorManager"),
			Map.entry("android/hardware/Sensor", "org/catrobat/web/android/Sensor"),
			Map.entry("android/hardware/SensorEvent", "org/catrobat/web/android/SensorEvent"),
			Map.entry("android/location/LocationManager", "org/catrobat/web/android/LocationManager"),
			Map.entry("android/location/Location", "org/catrobat/web/android/Location"),
			Map.entry("android/os/Vibrator", "org/catrobat/web/android/Vibrator"),
			Map.entry("android/media/MediaRecorder", "org/catrobat/web/android/MediaRecorder"),
			Map.entry("org/billthefarmer/mididriver/MidiDriver", "org/catrobat/web/android/MidiDriver"),
			Map.entry("org/billthefarmer/mididriver/MidiDriver$OnMidiStartListener", "org/catrobat/web/android/MidiDriver$OnMidiStartListener"),
			Map.entry("org/catrobat/catroid/web/WebConnectionHolder", "org/catrobat/web/catroid/WebConnectionHolder"),
			Map.entry("org/catrobat/catroid/web/WebConnection", "org/catrobat/web/catroid/WebConnection"),
			Map.entry("org/catrobat/catroid/web/WebConnection$WebRequestListener", "org/catrobat/web/catroid/WebConnection$WebRequestListener"),
			Map.entry("com/badlogic/gdx/backends/android/AndroidApplication", "org/catrobat/web/compat/WebAndroidApplication"),
			Map.entry("com/badlogic/gdx/backends/android/AndroidGraphics", "org/catrobat/web/compat/WebAndroidGraphics"),
			Map.entry("com/badlogic/gdx/backends/android/AndroidApplicationConfiguration", "org/catrobat/web/compat/WebAndroidApplicationConfiguration"));

	/**
	 * Android classes whose instances Catroid's own code gets as web subclasses: where it creates or extends one,
	 * the subclass takes its place. All other uses keep the SDK type, which the subclass still is. They let a brick's
	 * getView fill views the code export can read (codeview/CodeExport).
	 */
	static final Map<String, String> SUBSTITUTE = Map.of(
			"android/widget/TextView", "org/catrobat/web/codeview/CodeViews$Text",
			"android/widget/ArrayAdapter", "org/catrobat/web/codeview/CodeArrayAdapter",
			"android/text/SpannableStringBuilder", "org/catrobat/web/codeview/CodeSpannableStringBuilder");

	/** Creating or extending a SUBSTITUTE class in Catroid's code: the web subclass instead. */
	private static boolean substitute(ClassNode node) {
		if (!node.name.startsWith("org/catrobat/catroid/")) {
			return false;
		}
		boolean changed = false;
		if (SUBSTITUTE.containsKey(node.superName)) {
			node.superName = SUBSTITUTE.get(node.superName);
			changed = true;
		}
		for (MethodNode method : node.methods) {
			for (AbstractInsnNode insn = method.instructions.getFirst(); null != insn; insn = insn.getNext()) {
				if (insn instanceof TypeInsnNode type && Opcodes.NEW == type.getOpcode() && SUBSTITUTE.containsKey(type.desc)) {
					type.desc = SUBSTITUTE.get(type.desc);
					changed = true;
				} else if (insn instanceof MethodInsnNode call && Opcodes.INVOKESPECIAL == call.getOpcode() && "<init>".equals(call.name)
						&& SUBSTITUTE.containsKey(call.owner)) {
					call.owner = SUBSTITUTE.get(call.owner);
					changed = true;
				}
			}
		}
		return changed;
	}

	/**
	 * Catroid's text and bubble actors draw with android.graphics; only there those classes become canvas-backed
	 * web versions. Everywhere else the mockable ones stay (their defaults are what the rest of the stage relies on).
	 */
	static final Map<String, String> GRAPHICS = graphics("Bitmap", "Bitmap$Config", "Bitmap$CompressFormat", "Canvas", "Paint",
			"Paint$Style", "Paint$Align", "Path", "Path$FillType", "Rect", "RectF");

	private static Map<String, String> graphics(String... names) {
		Map<String, String> remap = new java.util.HashMap<>(REMAP);
		for (String name : names) {
			remap.put("android/graphics/" + name, "org/catrobat/web/android/graphics/" + name);
		}
		return Map.copyOf(remap);
	}

	/**
	 * The XML upgrade of very old projects (modifyXMLToSupportUnknownFields) edits an org.w3c.dom document, which the
	 * browser has only as its own DOM: in that class org.w3c.dom becomes web/java/Dom, and android.util.Pair a web one.
	 */
	private static final String XML_UPGRADE = "org/catrobat/catroid/io/BackwardCompatibleCatrobatLanguageXStream";
	static final Map<String, String> DOM = dom("Node", "Element", "Attr", "Document", "NodeList", "NamedNodeMap");

	private static Map<String, String> dom(String... names) {
		Map<String, String> remap = new java.util.HashMap<>(REMAP);
		for (String name : names) {
			remap.put("org/w3c/dom/" + name, "org/catrobat/web/java/Dom$" + name);
		}
		remap.put("android/util/Pair", "org/catrobat/web/android/Pair"); // modifyCameraBricks reads its fields
		return Map.copyOf(remap);
	}

	private static boolean drawsWithAndroidGraphics(String className) {
		for (String actor : new String[] {"org/catrobat/catroid/stage/ShowTextActor", "org/catrobat/catroid/stage/ShowBubbleActor",
				"org/catrobat/catroid/utils/ShowTextUtils"}) {
			if (className.equals(actor) || className.startsWith(actor + "$")) {
				return true;
			}
		}
		return false;
	}

	private static final String PLOT = "org/catrobat/catroid/content/actions/";

	/** owner.name+desc of instance or static JVM methods TeaVM lacks -> WebCompat method (receiver first). */
	static final Map<String, String> REDIRECT = Map.ofEntries(
			Map.entry("java/lang/Thread.setContextClassLoader(Ljava/lang/ClassLoader;)V", "setContextClassLoader"),
			Map.entry("java/lang/ClassLoader.getResources(Ljava/lang/String;)Ljava/util/Enumeration;", "getResources"),
			Map.entry("java/lang/ClassLoader.loadClass(Ljava/lang/String;)Ljava/lang/Class;", "loadClass"),
			Map.entry("java/util/concurrent/ConcurrentHashMap.keys()Ljava/util/Enumeration;", "keys"),
			Map.entry("org/catrobat/catroid/content/bricks/ConcurrentFormulaHashMap.keys()Ljava/util/Enumeration;", "keys"),
			Map.entry("java/util/UUID.nameUUIDFromBytes([B)Ljava/util/UUID;", "nameUUIDFromBytes"),
			Map.entry("org/catrobat/catroid/CatroidApplication.getAppContext()Landroid/content/Context;", "appContext"),
			Map.entry("android/content/res/Resources.getSystem()Landroid/content/res/Resources;", "systemResources"),
			Map.entry("android/view/LayoutInflater.from(Landroid/content/Context;)Landroid/view/LayoutInflater;", "layoutInflater"),
			Map.entry("android/preference/PreferenceManager.getDefaultSharedPreferences(Landroid/content/Context;)"
					+ "Landroid/content/SharedPreferences;", "defaultSharedPreferences"),
			Map.entry("java/util/Locale.forLanguageTag(Ljava/lang/String;)Ljava/util/Locale;", "forLanguageTag"),
			Map.entry("android/widget/ArrayAdapter.createFromResource(Landroid/content/Context;II)Landroid/widget/ArrayAdapter;",
					"arrayAdapterFromResource"),
			Map.entry("android/text/TextUtils.isEmpty(Ljava/lang/CharSequence;)Z", "isEmpty"),
			Map.entry("android/graphics/Color.argb(IIII)I", "argb"),
			Map.entry("org/catrobat/catroid/formulaeditor/FormulaSpannableStringBuilder.addColoredSquareToColorString("
					+ "Landroid/content/Context;Ljava/lang/String;FLandroid/text/SpannableStringBuilder;)V", "colorSquare"),
			// No activity and no fragments on the web: a user-defined brick's getView asks its context for them
			Map.entry("androidx/fragment/app/FragmentActivity.getSupportFragmentManager()Landroidx/fragment/app/FragmentManager;",
					"noFragmentManager"),
			Map.entry("androidx/fragment/app/FragmentManager.findFragmentById(I)Landroidx/fragment/app/Fragment;", "noFragment"),
			Map.entry("androidx/fragment/app/FragmentManager.findFragmentByTag(Ljava/lang/String;)Landroidx/fragment/app/Fragment;",
					"noFragment"),
			Map.entry("kotlin/time/TimeMark.elapsedNow()D", "elapsedNow"),
			Map.entry("kotlin/time/Duration.getInMilliseconds-impl(D)D", "durationMillis"),
			Map.entry("java/lang/Class.forName(Ljava/lang/String;ZLjava/lang/ClassLoader;)Ljava/lang/Class;", "forName"),
			Map.entry("java/lang/Class.getGenericSuperclass()Ljava/lang/reflect/Type;", "getGenericSuperclass"),
			Map.entry("java/lang/Class.getGenericInterfaces()[Ljava/lang/reflect/Type;", "getGenericInterfaces"),
			Map.entry("java/lang/Package.getImplementationVersion()Ljava/lang/String;", "implementationVersion"),
			Map.entry("com/badlogic/gdx/Files.absolute(Ljava/lang/String;)Lcom/badlogic/gdx/files/FileHandle;", "absolute"),
			Map.entry("org/catrobat/catroid/stage/StageActivity.finishStage()V", "finishStage"),
			Map.entry("org/catrobat/catroid/io/SoundManager.stopAllSounds()V", "stopAllSounds"),
			Map.entry("org/catrobat/catroid/io/SoundManager.clear()V", "clearSounds"),
			Map.entry("org/catrobat/catroid/io/SoundManager.pause()V", "pauseSounds"),
			Map.entry("org/catrobat/catroid/io/SoundManager.resume()V", "resumeSounds"),
			Map.entry("org/catrobat/catroid/content/ActionFactory.createSpeakAction(Lorg/catrobat/catroid/content/Sprite;"
					+ "Lcom/badlogic/gdx/scenes/scene2d/actions/SequenceAction;Lorg/catrobat/catroid/formulaeditor/Formula;)"
					+ "Lcom/badlogic/gdx/scenes/scene2d/Action;", "speakAction"),
			Map.entry("org/catrobat/catroid/content/ActionFactory.createSpeakAndWaitAction(Lorg/catrobat/catroid/content/Sprite;"
					+ "Lcom/badlogic/gdx/scenes/scene2d/actions/SequenceAction;Lorg/catrobat/catroid/formulaeditor/Formula;)"
					+ "Lcom/badlogic/gdx/scenes/scene2d/Action;", "speakAndWaitAction"),
			Map.entry("org/catrobat/catroid/content/ActionFactory.createOpenUrlAction(Lorg/catrobat/catroid/content/Sprite;"
					+ "Lcom/badlogic/gdx/scenes/scene2d/actions/SequenceAction;Lorg/catrobat/catroid/formulaeditor/Formula;)"
					+ "Lcom/badlogic/gdx/scenes/scene2d/Action;", "openUrlAction"),
			Map.entry(PLOT + "AskAction.askQuestion()V", "askQuestion"),
			Map.entry("org/catrobat/catroid/content/ActionFactory.createAskSpeechAction(Lorg/catrobat/catroid/content/Sprite;"
					+ "Lcom/badlogic/gdx/scenes/scene2d/actions/SequenceAction;Lorg/catrobat/catroid/formulaeditor/Formula;"
					+ "Lorg/catrobat/catroid/formulaeditor/UserVariable;)Lcom/badlogic/gdx/scenes/scene2d/Action;", "askSpeechAction"),
			Map.entry("org/catrobat/catroid/content/bricks/Brick.addActionToSequence(Lorg/catrobat/catroid/content/Sprite;"
					+ "Lorg/catrobat/catroid/content/actions/ScriptSequenceAction;)V", "addBrick"),
			Map.entry(PLOT + "SavePlotAction.writePlotToFile()V", "savePlot"),
			Map.entry(PLOT + "SharePlotAction.writeUsingSystemFilePicker()V", "sharePlot"),
			Map.entry("org/catrobat/catroid/plot/SVGPlotGenerator.writeToSVGFile(Ljava/io/File;Ljava/lang/String;)V", "svg"),
			Map.entry("org/catrobat/catroid/stage/StageActivity.getActiveCameraManager()Lorg/catrobat/catroid/camera/CameraManager;",
					"noCameraManager"),
			Map.entry("org/catrobat/catroid/stage/StageActivity.getActiveVibrationManager()Lorg/catrobat/catroid/utils/VibrationManager;",
					"noVibrationManager"),
			Map.entry("org/catrobat/catroid/stage/StageActivity.finishTestWithResult(Lorg/catrobat/catroid/stage/TestResult;)V",
					"finishTestWithResult"),
			Map.entry("org/catrobat/catroid/sensing/CollisionInformation.loadCollisionPolygon()V", "loadCollisionPolygon"),
			Map.entry("org/catrobat/catroid/common/LookData.getPixmap()Lcom/badlogic/gdx/graphics/Pixmap;", "lookPixmap"),
			Map.entry("android/opengl/GLUtils.texImage2D(IILorg/catrobat/web/android/graphics/Bitmap;I)V", "texImage2D"),
			Map.entry("android/opengl/GLES20.glBindTexture(II)V", "glBindTexture"),
			Map.entry("org/catrobat/catroid/sensing/CollisionInformation.calculateBubblePositions()V", "calculateBubblePositions"),
			Map.entry("org/catrobat/catroid/utils/ImageEditing.readMetaDataStringFromPNG(Ljava/lang/String;Ljava/lang/String;)Ljava/lang/String;",
					"readPngText"),
			Map.entry("org/catrobat/catroid/utils/Utils.md5Checksum(Ljava/io/File;)Ljava/lang/String;", "md5Checksum"),
			Map.entry("org/catrobat/catroid/utils/Utils.md5Checksum(Ljava/lang/String;)Ljava/lang/String;", "md5Checksum"),
			Map.entry("org/koin/java/KoinJavaComponent.get(Ljava/lang/Class;)Ljava/lang/Object;", "koinGet"),
			Map.entry("org/catrobat/catroid/content/actions/StoreCSVIntoUserListAction.extractOrReplaceSeperator(Ljava/lang/String;)C",
					"csvSeparator"),
			Map.entry("org/catrobat/catroid/io/DeviceUserDataAccessor.readMapFromJson()Ljava/util/Map;", "readDeviceData"),
			Map.entry("org/catrobat/catroid/io/DeviceUserDataAccessor.writeMapToJson(Ljava/util/Map;)V", "writeDeviceData"),
			Map.entry("kotlinx/coroutines/Dispatchers.getIO()Lkotlinx/coroutines/CoroutineDispatcher;", "inPlaceDispatcher"),
			Map.entry("kotlinx/coroutines/Dispatchers.getMain()Lkotlinx/coroutines/MainCoroutineDispatcher;", "mainDispatcher"),
			Map.entry("org/catrobat/catroid/stage/SpeechRecognitionHolderFactory.getInstance()Lorg/catrobat/catroid/stage/SpeechRecognitionHolderInterface;",
					"noSpeechRecognition"),
			Map.entry("com/thoughtworks/xstream/core/util/SerializationMembers.supportsReadObject(Ljava/lang/Class;Z)Z", "noSerializationHook"),
			Map.entry("com/thoughtworks/xstream/core/util/SerializationMembers.supportsWriteObject(Ljava/lang/Class;Z)Z", "noSerializationHook"),
			Map.entry("org/catrobat/catroid/formulaeditor/SensorHandler.isDeviceDefaultRotationLandscape()Z", "landscapeDevice"),
			Map.entry("com/badlogic/gdx/utils/GdxNativesLoader.load()V", "noNatives"),
			Map.entry("com/thoughtworks/xstream/core/JVM.isAWTAvailable()Z", "unavailable"),
			Map.entry("com/thoughtworks/xstream/core/JVM.isSwingAvailable()Z", "unavailable"),
			Map.entry("com/thoughtworks/xstream/core/JVM.isSQLAvailable()Z", "unavailable"),
			Map.entry("java/lang/Math.round(D)J", "round"),
			Map.entry("java/lang/Math.round(F)I", "round"),
			Map.entry("android/os/Handler.obtainMessage(ILjava/lang/Object;)Landroid/os/Message;", "obtainMessage"),
			Map.entry("org/catrobat/catroid/TrustedDomainManager.initializeTrustListPattern()Ljava/util/regex/Pattern;", "trustList"),
			Map.entry("org/catrobat/catroid/TrustedDomainManager.initializeUserTrustListPattern()Ljava/util/regex/Pattern;", "noUserTrustList"),
			Map.entry("okhttp3/internal/Util.canonicalizeHost(Ljava/lang/String;)Ljava/lang/String;", "canonicalizeHost"),
			Map.entry("java/nio/charset/Charset.forName(Ljava/lang/String;)Ljava/nio/charset/Charset;", "charsetForName"),
			Map.entry("org/catrobat/catroid/io/StorageOperations.copyStreamToFile(Ljava/io/InputStream;Ljava/io/File;)Ljava/io/File;",
					"copyStreamToFile"),
			Map.entry("java/io/File.delete()Z", "delete"),
			Map.entry("java/io/File.exists()Z", "exists"),
			Map.entry("java/io/File.createNewFile()Z", "createNewFile"),
			Map.entry("org/catrobat/catroid/io/StorageOperations.duplicateFile(Ljava/io/File;)Ljava/io/File;", "duplicateFile"),
			Map.entry("com/badlogic/gdx/graphics/PixmapIO.writePNG(Lcom/badlogic/gdx/files/FileHandle;Lcom/badlogic/gdx/graphics/Pixmap;)V",
					"writePNG"),
			Map.entry("org/catrobat/catroid/sensing/CollisionInformation.calculate()V", "calculateCollision"),
			Map.entry("com/thoughtworks/xstream/XStream.alias(Ljava/lang/String;Ljava/lang/Class;)V", "alias"),
			Map.entry("com/thoughtworks/xstream/XStream.aliasType(Ljava/lang/String;Ljava/lang/Class;)V", "aliasType"),
			Map.entry("com/thoughtworks/xstream/XStream.allowTypeHierarchy(Ljava/lang/Class;)V", "allowTypeHierarchy"),
			Map.entry("com/thoughtworks/xstream/XStream.allowTypes([Ljava/lang/Class;)V", "allowTypes"),
			Map.entry(XML_UPGRADE + ".getDocument(Ljava/io/File;)Lorg/catrobat/web/java/Dom$Document;", "xmlToUpgrade"),
			Map.entry(XML_UPGRADE + ".saveDocument(Lorg/catrobat/web/java/Dom$Document;Ljava/io/File;)V", "upgradedXml"),
			Map.entry("com/thoughtworks/xstream/XStream.registerConverterDynamically(Ljava/lang/String;I[Ljava/lang/Class;[Ljava/lang/Object;)V",
					"registerConverterDynamically"));

	/**
	 * Like REDIRECT, but only for calls from one class (and its inner classes), as "caller>owner.name+desc":
	 * the loudness sensor polls the microphone with a Handler, which elsewhere stays the mockable one, the vibrate
	 * brick finds Catroid's VibrationManager through a StageActivity, the colour sensors' viewport gets a size,
	 * XStream skips a slow check, and a script or condition that fails does not end the stage.
	 */
	static final Map<String, String> CALLER_REDIRECT = Map.ofEntries(
			Map.entry("org/catrobat/catroid/formulaeditor/SensorLoudness>android/os/Handler.postDelayed(Ljava/lang/Runnable;J)Z",
					"postDelayed"),
			Map.entry("org/catrobat/catroid/formulaeditor/SensorLoudness>android/os/Handler.removeCallbacks(Ljava/lang/Runnable;)V",
					"removeCallbacks"),
			Map.entry(PLOT + "VibrateAction>java/lang/ref/WeakReference.get()Ljava/lang/Object;", "vibrationStage"),
			Map.entry("org/catrobat/catroid/sensing/ColorCollisionDetection>com/badlogic/gdx/utils/viewport/Viewport.apply()V",
					"applyColorViewport"),
			Map.entry("org/catrobat/catroid/sensing/ColorAtXYDetection>com/badlogic/gdx/utils/viewport/Viewport.apply()V",
					"applyColorViewport"),
			Map.entry("com/thoughtworks/xstream/core/JVM>java/text/SimpleDateFormat.parse(Ljava/lang/String;)Ljava/util/Date;",
					"skipTimeZoneCheck"),
			Map.entry("org/catrobat/catroid/content/bricks/AskSpeechBrick>org/catrobat/catroid/content/bricks/Brick$ResourcesSet"
					+ ".addAll(Ljava/util/Collection;)Z", "askSpeechResources"),
			Map.entry("org/catrobat/catroid/common/ThreadScheduler>com/badlogic/gdx/scenes/scene2d/Action.act(F)Z", "runScript"),
			Map.entry("org/catrobat/catroid/content/ConditionScriptTrigger>org/catrobat/catroid/formulaeditor/Formula"
					+ ".interpretBoolean(Lorg/catrobat/catroid/content/Scope;)Z", "interpretCondition"));

	private static final String COLLISION = "org/catrobat/catroid/sensing/CollisionInformation$Companion.";

	/**
	 * Private Catroid methods the player calls itself: ProjectLoader reads old projects as loadProject does,
	 * BrowserHandoff and WebCompat read the open URL brick's URL and export plots with Catroid's file names and SVG,
	 * and WebCompat simplifies a look's collision outline with Catroid's own steps.
	 */
	static final Set<String> OPEN = Set.of("org/catrobat/catroid/io/XstreamSerializer.prepareXstream(Ljava/lang/Class;Ljava/lang/Class;)V",
			XML_UPGRADE + ".modifyXMLToSupportUnknownFields(Ljava/io/File;)V", PLOT + "SavePlotAction.getFileName()Ljava/lang/String;",
			PLOT + "SharePlotAction.getFileName()Ljava/lang/String;", PLOT + "WebAction.interpretUrl()Z",
			"org/catrobat/catroid/plot/SVGPlotGenerator.generateSVGContent(Ljava/lang/String;)Ljava/lang/String;",
			COLLISION + "getPointsFromPolygonVertices(Ljava/util/List;)Ljava/util/List;",
			COLLISION + "simplifyPolygon(Ljava/util/List;IIF)Ljava/util/ArrayList;",
			COLLISION + "createPolygonFromPoints(Ljava/util/List;)Lcom/badlogic/gdx/math/Polygon;");

	static PrintStream report;

	public static void main(String[] args) throws Exception {
		if (null != System.getenv("STUB_REPORT")) {
			report = new PrintStream(new FileOutputStream(System.getenv("STUB_REPORT"), true), true);
		}
		Set<String> missing = new HashSet<>();
		for (String line : Files.readAllLines(Path.of(args[0]))) {
			String symbol = symbol(line);
			if (null != symbol) {
				missing.add(symbol);
			}
		}

		int[] stats = new int[2];
		try (ZipFile in = new ZipFile(args[1]); ZipOutputStream out = new ZipOutputStream(Files.newOutputStream(Path.of(args[2])))) {
			Set<String> noArgConstructors = noArgConstructors(in);
			for (Enumeration<? extends ZipEntry> e = in.entries(); e.hasMoreElements(); ) {
				ZipEntry entry = e.nextElement();
				if (entry.isDirectory()) {
					continue;
				}
				if (REMAP.containsKey(entry.getName().replace(".class", ""))) {
					continue; // replaced by its web version
				}
				byte[] bytes;
				try (InputStream s = in.getInputStream(entry)) {
					bytes = s.readAllBytes();
				}
				if (entry.getName().endsWith(".class") && !entry.getName().startsWith("META-INF/")) {
					bytes = rewrite(bytes, missing, noArgConstructors, stats);
				}
				out.putNextEntry(new ZipEntry(entry.getName()));
				out.write(bytes);
				out.closeEntry();
			}
		}
		System.out.println(Path.of(args[1]).getFileName() + ": " + stats[0] + " calls redirected, " + stats[1] + " methods stubbed");
	}

	/** "Method a.b.C.m(I)V was not found" -> "a/b/C.m(I)V"; classes and fields -> "a/b/C" / "a/b/C.f". */
	static String symbol(String raw) {
		String line = raw;
		if (line.contains(", which is missing in the classpath")) {
			String[] words = line.split(" ");
			return words[words.length - 7].replace(",", "").replace('.', '/'); // "... implements a.B, which is missing in the classpath"
		}
		if (line.startsWith("Native method ") && line.contains(" has no implementation")) {
			line = "Method " + line.substring("Native method ".length(), line.indexOf(" has no implementation")) + " was not found";
		}
		String[] parts = line.trim().split(" ");
		if (parts.length < 2 || !line.contains("was not found")) {
			return null;
		}
		String s = parts[1];
		if ("Class".equals(parts[0])) {
			return s.replace('.', '/');
		}
		int paren = s.indexOf('(');
		String head = paren < 0 ? s : s.substring(0, paren);
		int dot = head.lastIndexOf('.');
		return head.substring(0, dot).replace('.', '/') + "." + head.substring(dot + 1) + (paren < 0 ? "" : s.substring(paren));
	}

	static byte[] rewrite(byte[] bytes, Set<String> missing, Set<String> noArgConstructors, int[] stats) {
		ClassNode node = new ClassNode();
		String owner = new ClassReader(bytes).getClassName();
		boolean graphics = drawsWithAndroidGraphics(owner);
		boolean dom = XML_UPGRADE.equals(owner);
		new ClassReader(bytes).accept(new ClassRemapper(node, new SimpleRemapper(Opcodes.ASM9, graphics ? GRAPHICS : dom ? DOM : REMAP)), 0);
		boolean changed = graphics | dom | mentionsRemapped(bytes) | addNoArgConstructor(node, noArgConstructors) | substitute(node);
		if (node.interfaces.removeIf(missing::contains)) {
			changed = true; // the class works without claiming a type the browser lacks
		}
		if (null != node.superName && missing.contains(node.superName)) {
			node.superName = "java/lang/Object";
			changed = true;
		}
		for (MethodNode method : node.methods) {
			if (OPEN.contains(node.name + "." + method.name + method.desc)) {
				method.access = method.access & ~Opcodes.ACC_PRIVATE | Opcodes.ACC_PUBLIC;
				changed = true;
			}
			String reason = null; // why the method is stubbed: the first missing thing it uses
			if (0 != (method.access & Opcodes.ACC_NATIVE) && missing.contains(node.name + "." + method.name + method.desc)) {
				method.access &= ~Opcodes.ACC_NATIVE; // JNI code has no browser counterpart
				reason = "native";
			}
			if (node.name.startsWith("org/catrobat/catroid/") && roundFloats(method)) {
				changed = true;
			}
			for (AbstractInsnNode insn = method.instructions.getFirst(); null != insn; insn = insn.getNext()) {
				if (insn instanceof MethodInsnNode call && isClassLookup(call) && previousInstruction(call) instanceof LdcInsnNode name
						&& name.cst instanceof String className) {
					// Java 1.4-style Foo.class: ldc "a.b.Foo"; invokestatic class$. TeaVM resolves names only for
					// classes a reflection policy lists, so turn it back into a real class literal.
					name.cst = className.startsWith("[") ? Type.getType(className.replace('.', '/')) : Type.getObjectType(className.replace('.', '/'));
					node.version = Math.max(node.version, Opcodes.V1_5); // ldc of a class needs class file version 49
					method.instructions.remove(call);
					insn = name;
					changed = true;
					if (null == reason) {
						reason = missingUse(name, missing); // now a Foo.class constant like any other
					}
					continue;
				}
				if (insn instanceof MethodInsnNode call) {
					String target = REDIRECT.get(call.owner + "." + call.name + call.desc);
					if (null == target) {
						target = CALLER_REDIRECT.get(node.name.split("\\$")[0] + ">" + call.owner + "." + call.name + call.desc);
					}
					if (null == target && "setContextClassLoader".equals(call.name) && "(Ljava/lang/ClassLoader;)V".equals(call.desc)) {
						target = "setContextClassLoader"; // also on Thread subclasses
					}
					if (null != target) {
						if ("noFragmentManager".equals(target) && previousInstruction(call) instanceof TypeInsnNode cast
								&& Opcodes.CHECKCAST == cast.getOpcode()) {
							method.instructions.remove(cast); // ((FragmentActivity) context): the web's context is none
						}
						if (call.getOpcode() != Opcodes.INVOKESTATIC) {
							call.desc = "(L" + receiver(call.owner, target) + ";" + call.desc.substring(1);
						}
						call.setOpcode(Opcodes.INVOKESTATIC);
						call.owner = COMPAT;
						call.name = target;
						call.itf = false;
						stats[0]++;
						changed = true;
						continue;
					}
				}
				if (null == reason) {
					reason = missingUse(insn, missing);
				}
			}
			if (null != reason && 0 == (method.access & Opcodes.ACC_ABSTRACT)) {
				InsnList body = new InsnList();
				body.add(new TypeInsnNode(Opcodes.NEW, "java/lang/UnsupportedOperationException"));
				body.add(new InsnNode(Opcodes.DUP));
				body.add(new LdcInsnNode("Not available on the web: " + node.name + "." + method.name));
				body.add(new MethodInsnNode(Opcodes.INVOKESPECIAL, "java/lang/UnsupportedOperationException", "<init>", "(Ljava/lang/String;)V", false));
				body.add(new InsnNode(Opcodes.ATHROW));
				method.instructions = body;
				method.tryCatchBlocks.clear();
				method.localVariables = null;
				method.visibleLocalVariableAnnotations = null; // they point at labels of the old body
				method.invisibleLocalVariableAnnotations = null;
				method.maxStack = 3;
				method.maxLocals = Math.max(Type.getArgumentsAndReturnSizes(method.desc) >> 2, 1);
				stats[1]++;
				if (null != report) {
					report.println(node.name + "." + method.name + method.desc + "\t" + reason);
				}
				changed = true;
			}
		}
		if (!changed) {
			return bytes;
		}
		ClassWriter writer = new ClassWriter(0);
		node.accept(writer);
		return writer.toByteArray();
	}

	/** Classes in this jar that have a no-argument constructor, plus Object. */
	private static Set<String> noArgConstructors(ZipFile jar) throws Exception {
		Set<String> found = new HashSet<>(Set.of("java/lang/Object"));
		for (Enumeration<? extends ZipEntry> e = jar.entries(); e.hasMoreElements(); ) {
			ZipEntry entry = e.nextElement();
			if (!entry.getName().endsWith(".class") || entry.getName().startsWith("META-INF/")) {
				continue;
			}
			try (InputStream s = jar.getInputStream(entry)) {
				ClassNode node = new ClassNode();
				new ClassReader(s.readAllBytes()).accept(node, ClassReader.SKIP_CODE);
				if (node.methods.stream().anyMatch(m -> "<init>".equals(m.name) && "()V".equals(m.desc))) {
					found.add(node.name);
				}
			}
		}
		return found;
	}

	/**
	 * XStream builds Catroid classes that lack a no-argument constructor through Java serialization, which the browser
	 * does not have: it skips their constructors and only runs the no-argument one of the first non-Serializable
	 * superclass. This one runs the direct superclass's instead, so XStream finds a plain no-argument constructor and
	 * then sets the fields from the XML. The difference: superclass field initializers run, such as
	 * BrickBaseType.brickId, which XStream then overwrites when the XML has the field.
	 */
	private static boolean addNoArgConstructor(ClassNode node, Set<String> noArgConstructors) {
		if (!node.name.startsWith("org/catrobat/catroid/") || !noArgConstructors.contains(node.superName)
				|| 0 != (node.access & (Opcodes.ACC_INTERFACE | Opcodes.ACC_ABSTRACT | Opcodes.ACC_ENUM))
				|| noArgConstructors.contains(node.name)) {
			return false;
		}
		MethodNode constructor = new MethodNode(Opcodes.ACC_PUBLIC, "<init>", "()V", null, null);
		constructor.instructions.add(new VarInsnNode(Opcodes.ALOAD, 0));
		constructor.instructions.add(new MethodInsnNode(Opcodes.INVOKESPECIAL, node.superName, "<init>", "()V", false));
		constructor.instructions.add(new InsnNode(Opcodes.RETURN));
		constructor.maxStack = 1;
		constructor.maxLocals = 1;
		node.methods.add(constructor);
		return true;
	}

	/** Skips labels and line numbers: javac may put a line number between the ldc and its class$ call. */
	private static AbstractInsnNode previousInstruction(AbstractInsnNode insn) {
		AbstractInsnNode previous = insn.getPrevious();
		while (null != previous && previous.getOpcode() < 0) {
			previous = previous.getPrevious();
		}
		return previous;
	}

	private static boolean isClassLookup(MethodInsnNode call) {
		return Opcodes.INVOKESTATIC == call.getOpcode() && "class$".equals(call.name) && "(Ljava/lang/String;)Ljava/lang/Class;".equals(call.desc);
	}

	/** The missing method, field, class or Foo.class constant an instruction uses, or null. */
	private static String missingUse(AbstractInsnNode insn, Set<String> missing) {
		String[] uses = switch (insn) {
			case MethodInsnNode call -> new String[] {call.owner + "." + call.name + call.desc, call.owner};
			case FieldInsnNode field -> new String[] {field.owner + "." + field.name, field.owner};
			case TypeInsnNode type -> new String[] {type.desc};
			case LdcInsnNode ldc when ldc.cst instanceof Type t && Type.OBJECT == t.getSort() -> new String[] {t.getInternalName()};
			default -> new String[0];
		};
		for (String use : uses) {
			if (missing.contains(use)) {
				return use;
			}
		}
		return null;
	}

	/** Remapped names sit in the constant pool, so a byte search finds every class the remap changes. */
	private static boolean mentionsRemapped(byte[] bytes) {
		String text = new String(bytes, StandardCharsets.ISO_8859_1);
		return REMAP.keySet().stream().anyMatch(text::contains);
	}

	/**
	 * TeaVM computes Java floats as JavaScript doubles and never rounds them, so 100 steps at 90 degrees end at
	 * 100.00000000000006 instead of 100. After each float operation, conversion and constant in Catroid's own code,
	 * WebCompat.fround rounds to float as the JVM does (Math.fround), and so after every float that Catroid reads from a
	 * call or field. gdx's own float math stays as TeaVM makes it.
	 */
	private static boolean roundFloats(MethodNode method) {
		boolean changed = false;
		for (AbstractInsnNode insn = method.instructions.getFirst(); null != insn; insn = insn.getNext()) {
			boolean producesFloat = switch (insn.getOpcode()) {
				case Opcodes.FADD, Opcodes.FSUB, Opcodes.FMUL, Opcodes.FDIV, Opcodes.FREM, Opcodes.D2F, Opcodes.I2F, Opcodes.L2F -> true;
				case Opcodes.LDC -> ((LdcInsnNode) insn).cst instanceof Float;
				// what gdx and the class library hand back, e.g. an actor's x after gdx's own moveBy
				case Opcodes.INVOKEVIRTUAL, Opcodes.INVOKESTATIC, Opcodes.INVOKEINTERFACE, Opcodes.INVOKESPECIAL ->
						((MethodInsnNode) insn).desc.endsWith(")F") && !COMPAT.equals(((MethodInsnNode) insn).owner);
				case Opcodes.GETFIELD, Opcodes.GETSTATIC -> "F".equals(((FieldInsnNode) insn).desc);
				default -> false;
			};
			if (producesFloat) {
				AbstractInsnNode round = new MethodInsnNode(Opcodes.INVOKESTATIC, COMPAT, "fround", "(F)F", false);
				method.instructions.insert(insn, round);
				insn = round;
				changed = true;
			}
		}
		return changed;
	}

	private static String receiver(String owner, String target) {
		return switch (target) {
			case "setContextClassLoader" -> "java/lang/Thread";
			case "getResources", "loadClass" -> "java/lang/ClassLoader";
			case "keys" -> "java/util/concurrent/ConcurrentHashMap";
			case "elapsedNow" -> "kotlin/time/TimeMark";
			case "getGenericSuperclass" -> "java/lang/Class";
			case "noFragmentManager", "colorSquare" -> "java/lang/Object";
			default -> owner;
		};
	}
}
