package com.kiryana.pos;

import android.Manifest;
import android.annotation.SuppressLint;
import android.content.ContentValues;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.content.pm.PackageManager;
import android.content.res.AssetManager;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.os.Environment;
import android.print.PrintAttributes;
import android.print.PrintDocumentAdapter;
import android.print.PrintManager;
import android.provider.MediaStore;
import android.view.Gravity;
import android.view.View;
import android.webkit.CookieManager;
import android.webkit.JavascriptInterface;
import android.webkit.PermissionRequest;
import android.webkit.URLUtil;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.FrameLayout;
import android.widget.ImageView;
import android.widget.LinearLayout;
import android.widget.ProgressBar;
import android.widget.ScrollView;
import android.widget.TextView;
import android.widget.Toast;

import androidx.activity.result.ActivityResultLauncher;
import androidx.activity.result.contract.ActivityResultContracts;
import androidx.annotation.NonNull;
import androidx.appcompat.app.AppCompatActivity;
import androidx.core.app.ActivityCompat;
import androidx.core.content.ContextCompat;

import org.json.JSONObject;

import java.io.BufferedInputStream;
import java.io.BufferedReader;
import java.io.ByteArrayOutputStream;
import java.io.File;
import java.io.FileInputStream;
import java.io.FileOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.io.InputStreamReader;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.InetSocketAddress;
import java.net.Socket;
import java.net.URL;
import java.nio.charset.StandardCharsets;
import java.util.Map;
import java.util.zip.ZipEntry;
import java.util.zip.ZipInputStream;

public class MainActivity extends AppCompatActivity {

    private static final int PORT = 18080;
    private static final int REQ_CAMERA = 1001;
    private static final String BASE_URL = "http://127.0.0.1:" + PORT + "/";
    private static final String OTA_VERSION_URL = "https://github.com/laiqahmadkhawaja/Kiryana/releases/download/latest/version.json";
    private static final String OTA_ZIP_URL = "https://github.com/laiqahmadkhawaja/Kiryana/releases/download/latest/www-update.zip";
    private static final String BACKUP_SUBDIR = "KiryanaPOS";
    private static final String BACKUP_FILENAME = "kiryana_latest_backup.db";

    private WebView webView;
    private LinearLayout loadingLayout;
    private Process phpProcess;
    private PermissionRequest pendingWebPermissionRequest;
    private ValueCallback<Uri[]> fileUploadCallback;
    private ActivityResultLauncher<Intent> fileChooserLauncher;
    private final StringBuilder phpLog = new StringBuilder();

    @SuppressLint("SetJavaScriptEnabled")
    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);

        // Fresh launch (app was completely closed): clear PHP session cookies & session files so login is required.
        // If app is merely in Recents, onCreate() does not run again and session continues seamlessly.
        if (savedInstanceState == null) {
            CookieManager.getInstance().removeAllCookies(null);
            CookieManager.getInstance().flush();
            File[] cacheFiles = getCacheDir().listFiles();
            if (cacheFiles != null) {
                for (File f : cacheFiles) {
                    if (f.getName().startsWith("sess_")) {
                        //noinspection ResultOfMethodCallIgnored
                        f.delete();
                    }
                }
            }
        }

        fileChooserLauncher = registerForActivityResult(
                new ActivityResultContracts.StartActivityForResult(),
                result -> {
                    if (fileUploadCallback != null) {
                        Uri[] results = null;
                        if (result.getResultCode() == RESULT_OK && result.getData() != null) {
                            Uri dataUri = result.getData().getData();
                            if (dataUri != null) {
                                results = new Uri[]{dataUri};
                            } else {
                                results = WebChromeClient.FileChooserParams.parseResult(result.getResultCode(), result.getData());
                            }
                        }
                        fileUploadCallback.onReceiveValue(results);
                        fileUploadCallback = null;
                    }
                }
        );

        FrameLayout root = new FrameLayout(this);

        webView = new WebView(this);
        webView.setVisibility(View.GONE);
        WebSettings settings = webView.getSettings();
        settings.setJavaScriptEnabled(true);
        settings.setDomStorageEnabled(true);
        settings.setAllowFileAccess(true);
        settings.setJavaScriptCanOpenWindowsAutomatically(true);
        settings.setSupportMultipleWindows(false);
        settings.setMediaPlaybackRequiresUserGesture(false);

        webView.setWebViewClient(new WebViewClient() {
            @Override
            public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
                return false;
            }

            @Override
            public void onReceivedError(WebView view, WebResourceRequest request, WebResourceError error) {
                if (request != null && request.isForMainFrame()) {
                    showErrorScreen("WebView Error: " + error.getDescription() + "\nURL: " + request.getUrl());
                }
            }
        });

        webView.setWebChromeClient(new WebChromeClient() {
            @Override
            public void onPermissionRequest(final PermissionRequest request) {
                runOnUiThread(() -> {
                    boolean needsCamera = false;
                    for (String res : request.getResources()) {
                        if (PermissionRequest.RESOURCE_VIDEO_CAPTURE.equals(res)) {
                            needsCamera = true;
                            break;
                        }
                    }
                    if (needsCamera && ContextCompat.checkSelfPermission(MainActivity.this, Manifest.permission.CAMERA) != PackageManager.PERMISSION_GRANTED) {
                        pendingWebPermissionRequest = request;
                        ActivityCompat.requestPermissions(MainActivity.this, new String[]{Manifest.permission.CAMERA}, REQ_CAMERA);
                    } else {
                        request.grant(request.getResources());
                    }
                });
            }

            @Override
            public boolean onShowFileChooser(WebView webView, ValueCallback<Uri[]> filePathCallback, FileChooserParams fileChooserParams) {
                if (fileUploadCallback != null) {
                    fileUploadCallback.onReceiveValue(null);
                }
                fileUploadCallback = filePathCallback;
                try {
                    Intent intent = new Intent(Intent.ACTION_OPEN_DOCUMENT);
                    intent.addCategory(Intent.CATEGORY_OPENABLE);
                    intent.setType("*/*");
                    fileChooserLauncher.launch(intent);
                } catch (Exception e) {
                    try {
                        Intent fallback = new Intent(Intent.ACTION_GET_CONTENT);
                        fallback.addCategory(Intent.CATEGORY_OPENABLE);
                        fallback.setType("*/*");
                        fileChooserLauncher.launch(fallback);
                    } catch (Exception ex) {
                        fileUploadCallback.onReceiveValue(null);
                        fileUploadCallback = null;
                        Toast.makeText(MainActivity.this, "Cannot open file picker: " + ex.getMessage(), Toast.LENGTH_LONG).show();
                        return false;
                    }
                }
                return true;
            }
        });

        webView.addJavascriptInterface(new AndroidBridge(), "KiryanaAndroid");

        webView.setDownloadListener((url, userAgent, contentDisposition, mimetype, contentLength) -> {
            String filename = URLUtil.guessFileName(url, contentDisposition, mimetype);
            if (!filename.endsWith(".db") && url.contains("backup.php")) {
                filename = "kiryana_db_backup.db";
            }
            String finalName = filename;
            String cookies = CookieManager.getInstance().getCookie(url);
            new Thread(() -> saveFileToDownloads(url, cookies, finalName, mimetype)).start();
        });
        root.addView(webView, new FrameLayout.LayoutParams(
                FrameLayout.LayoutParams.MATCH_PARENT,
                FrameLayout.LayoutParams.MATCH_PARENT));

        // Loading overlay: app logo centered with circular loading animation around it
        loadingLayout = new LinearLayout(this);
        loadingLayout.setOrientation(LinearLayout.VERTICAL);
        loadingLayout.setGravity(Gravity.CENTER);
        loadingLayout.setBackgroundColor(0xFFF8FAFC);

        float density = getResources().getDisplayMetrics().density;
        int ringSize = (int) (132 * density);
        int logoSize = (int) (84 * density);

        FrameLayout logoRing = new FrameLayout(this);
        ProgressBar pb = new ProgressBar(this, null, android.R.attr.progressBarStyleLarge);
        pb.getIndeterminateDrawable().setColorFilter(0xFF166534, android.graphics.PorterDuff.Mode.SRC_IN);
        FrameLayout.LayoutParams pbParams = new FrameLayout.LayoutParams(ringSize, ringSize);
        pbParams.gravity = Gravity.CENTER;
        logoRing.addView(pb, pbParams);

        ImageView logoImg = new ImageView(this);
        logoImg.setImageResource(R.mipmap.ic_launcher_round);
        FrameLayout.LayoutParams imgParams = new FrameLayout.LayoutParams(logoSize, logoSize);
        imgParams.gravity = Gravity.CENTER;
        logoRing.addView(logoImg, imgParams);

        loadingLayout.addView(logoRing, new LinearLayout.LayoutParams(ringSize, ringSize));

        root.addView(loadingLayout, new FrameLayout.LayoutParams(
                FrameLayout.LayoutParams.MATCH_PARENT,
                FrameLayout.LayoutParams.MATCH_PARENT));

        setContentView(root);

        if (ContextCompat.checkSelfPermission(this, Manifest.permission.CAMERA) != PackageManager.PERMISSION_GRANTED) {
            ActivityCompat.requestPermissions(this, new String[]{Manifest.permission.CAMERA}, REQ_CAMERA);
        }

        new Thread(this::bootOfflineServer).start();
    }

    @Override
    public void onRequestPermissionsResult(int requestCode, @NonNull String[] permissions, @NonNull int[] grantResults) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults);
        if (requestCode == REQ_CAMERA && pendingWebPermissionRequest != null) {
            if (grantResults.length > 0 && grantResults[0] == PackageManager.PERMISSION_GRANTED) {
                pendingWebPermissionRequest.grant(pendingWebPermissionRequest.getResources());
            } else {
                pendingWebPermissionRequest.deny();
            }
            pendingWebPermissionRequest = null;
        }
    }

    private void setStatus(String text) {
        // Intentionally silent: logo + spinner only
    }

    private void appendLog(String line) {
        synchronized (phpLog) {
            if (phpLog.length() > 4000) {
                phpLog.delete(0, phpLog.length() - 2000);
            }
            phpLog.append(line).append("\n");
        }
    }

    private void showErrorScreen(String msg) {
        runOnUiThread(() -> {
            String exitInfo = "";
            if (phpProcess != null) {
                try {
                    exitInfo = "\nPHP Exit Code: " + phpProcess.exitValue();
                } catch (IllegalThreadStateException e) {
                    exitInfo = "\nPHP Process: still running";
                }
            }
            String logs;
            synchronized (phpLog) {
                logs = phpLog.toString();
            }
            String fullMsg = msg + exitInfo + "\n\n--- PHP Logs ---\n" + logs;

            loadingLayout.removeAllViews();
            loadingLayout.setVisibility(View.VISIBLE);
            webView.setVisibility(View.GONE);

            ScrollView sv = new ScrollView(this);
            TextView tv = new TextView(this);
            tv.setText(fullMsg);
            tv.setPadding(32, 48, 32, 32);
            tv.setTextSize(13f);
            tv.setTextIsSelectable(true);
            sv.addView(tv);
            loadingLayout.addView(sv, new LinearLayout.LayoutParams(
                    LinearLayout.LayoutParams.MATCH_PARENT,
                    LinearLayout.LayoutParams.MATCH_PARENT));
        });
    }

    private void checkAndApplyOtaUpdate(File wwwDir) {
        try {
            String localCommit = "";
            File localVerFile = new File(wwwDir, "ota_version.json");
            if (localVerFile.exists()) {
                try (FileInputStream fis = new FileInputStream(localVerFile)) {
                    byte[] data = readAllBytes(fis);
                    JSONObject obj = new JSONObject(new String(data, StandardCharsets.UTF_8));
                    localCommit = obj.optString("commit", "");
                }
            }

            HttpURLConnection conn = (HttpURLConnection) new URL(OTA_VERSION_URL).openConnection();
            conn.setConnectTimeout(2500);
            conn.setReadTimeout(2500);
            conn.setInstanceFollowRedirects(true);
            if (conn.getResponseCode() != 200) {
                conn.disconnect();
                return;
            }

            String remoteJson;
            try (InputStream is = conn.getInputStream()) {
                remoteJson = new String(readAllBytes(is), StandardCharsets.UTF_8);
            }
            conn.disconnect();

            JSONObject remoteObj = new JSONObject(remoteJson);
            String remoteCommit = remoteObj.optString("commit", "");
            if (remoteCommit.isEmpty() || remoteCommit.equals(localCommit)) {
                return;
            }

            setStatus("نئی اپڈیٹ ڈاؤن لوڈ ہو رہی ہے...\nDownloading Update (" + remoteCommit.substring(0, Math.min(7, remoteCommit.length())) + ")...");

            HttpURLConnection zipConn = (HttpURLConnection) new URL(OTA_ZIP_URL).openConnection();
            zipConn.setConnectTimeout(5000);
            zipConn.setReadTimeout(20000);
            zipConn.setInstanceFollowRedirects(true);
            if (zipConn.getResponseCode() != 200) {
                zipConn.disconnect();
                return;
            }

            String canonicalDest = wwwDir.getCanonicalPath() + File.separator;
            try (ZipInputStream zis = new ZipInputStream(new BufferedInputStream(zipConn.getInputStream()))) {
                ZipEntry entry;
                byte[] buf = new byte[8192];
                while ((entry = zis.getNextEntry()) != null) {
                    File outFile = new File(wwwDir, entry.getName());
                    if (!outFile.getCanonicalPath().startsWith(canonicalDest)) {
                        continue; // Skip unsafe paths
                    }
                    if (entry.isDirectory()) {
                        outFile.mkdirs();
                    } else {
                        File parent = outFile.getParentFile();
                        if (parent != null && !parent.exists()) parent.mkdirs();
                        try (FileOutputStream fos = new FileOutputStream(outFile)) {
                            int len;
                            while ((len = zis.read(buf)) > 0) {
                                fos.write(buf, 0, len);
                            }
                        }
                    }
                    zis.closeEntry();
                }
            }
            zipConn.disconnect();
            appendLog("OTA updated to " + remoteCommit);
        } catch (Exception e) {
            appendLog("OTA skipped (offline or unavailable): " + e.getMessage());
        }
    }

    public class AndroidBridge {
        @JavascriptInterface
        public void exportSqliteBackup() {
            new Thread(() -> {
                File dbFile = new File(getFilesDir(), "kiryana.db");
                if (!dbFile.exists()) {
                    notifyBackupResult(false, "Database file not found at " + dbFile.getAbsolutePath());
                    return;
                }
                String ts = new java.text.SimpleDateFormat("yyyyMMdd_HHmmss", java.util.Locale.US).format(new java.util.Date());
                String filename = "kiryana_db_backup_" + ts + ".db";
                try (InputStream in = new FileInputStream(dbFile)) {
                    if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                        ContentValues values = new ContentValues();
                        values.put(MediaStore.Downloads.DISPLAY_NAME, filename);
                        values.put(MediaStore.Downloads.MIME_TYPE, "application/octet-stream");
                        values.put(MediaStore.Downloads.RELATIVE_PATH, Environment.DIRECTORY_DOWNLOADS);
                        Uri uri = getContentResolver().insert(MediaStore.Downloads.EXTERNAL_CONTENT_URI, values);
                        if (uri == null) {
                            throw new IOException("MediaStore returned null URI");
                        }
                        try (OutputStream out = getContentResolver().openOutputStream(uri)) {
                            if (out == null) throw new IOException("Failed to open output stream");
                            copyStream(in, out);
                        }
                    } else {
                        File dir = Environment.getExternalStoragePublicDirectory(Environment.DIRECTORY_DOWNLOADS);
                        if (!dir.exists()) dir.mkdirs();
                        try (OutputStream out = new FileOutputStream(new File(dir, filename))) {
                            copyStream(in, out);
                        }
                    }
                    notifyBackupResult(true, "بیک اپ محفوظ ہو گیا (Downloads/" + filename + ")");
                } catch (Exception e) {
                    notifyBackupResult(false, "Backup error: " + e.getMessage());
                }
            }).start();
        }
    }

    private void notifyBackupResult(boolean ok, String message) {
        runOnUiThread(() -> {
            Toast.makeText(MainActivity.this, message, Toast.LENGTH_LONG).show();
            if (webView != null) {
                String js = "if(window.onAndroidBackupResult){window.onAndroidBackupResult("
                        + (ok ? "true" : "false") + "," + JSONObject.quote(message) + ");}";
                webView.evaluateJavascript(js, null);
            }
        });
    }

    private void saveFileToDownloads(String fileUrl, String cookies, String filename, String mimetype) {
        try {
            HttpURLConnection conn = (HttpURLConnection) new URL(fileUrl).openConnection();
            if (cookies != null && !cookies.isEmpty()) {
                conn.setRequestProperty("Cookie", cookies);
            }
            conn.setConnectTimeout(5000);
            conn.setReadTimeout(30000);
            int code = conn.getResponseCode();
            if (code != 200) {
                conn.disconnect();
                runOnUiThread(() -> Toast.makeText(this, "Download failed (" + code + ")", Toast.LENGTH_LONG).show());
                return;
            }

            try (InputStream in = conn.getInputStream()) {
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                    ContentValues values = new ContentValues();
                    values.put(MediaStore.Downloads.DISPLAY_NAME, filename);
                    values.put(MediaStore.Downloads.MIME_TYPE, mimetype != null ? mimetype : "application/octet-stream");
                    values.put(MediaStore.Downloads.RELATIVE_PATH, Environment.DIRECTORY_DOWNLOADS);
                    Uri uri = getContentResolver().insert(MediaStore.Downloads.EXTERNAL_CONTENT_URI, values);
                    if (uri != null) {
                        try (OutputStream out = getContentResolver().openOutputStream(uri)) {
                            copyStream(in, out);
                        }
                    }
                } else {
                    File dir = Environment.getExternalStoragePublicDirectory(Environment.DIRECTORY_DOWNLOADS);
                    if (!dir.exists()) dir.mkdirs();
                    File outFile = new File(dir, filename);
                    try (OutputStream out = new FileOutputStream(outFile)) {
                        copyStream(in, out);
                    }
                }
            }
            conn.disconnect();
            runOnUiThread(() -> Toast.makeText(this, "بیک اپ محفوظ ہو گیا (Downloads): " + filename, Toast.LENGTH_LONG).show());
        } catch (Exception e) {
            runOnUiThread(() -> Toast.makeText(this, "Backup error: " + e.getMessage(), Toast.LENGTH_LONG).show());
        }
    }

    private void copyStream(InputStream in, OutputStream out) throws IOException {
        byte[] buf = new byte[8192];
        int len;
        while ((len = in.read(buf)) > 0) {
            out.write(buf, 0, len);
        }
    }

    private byte[] readAllBytes(InputStream is) throws IOException {
        ByteArrayOutputStream baos = new ByteArrayOutputStream();
        byte[] buf = new byte[4096];
        int len;
        while ((len = is.read(buf)) > 0) {
            baos.write(buf, 0, len);
        }
        return baos.toByteArray();
    }

    private void bootOfflineServer() {
        try {
            File wwwDir = new File(getFilesDir(), "www");
            File dbFile = new File(getFilesDir(), "kiryana.db");
            File tmpDir = getCacheDir();

            SharedPreferences prefs = getSharedPreferences("kiryana_prefs", MODE_PRIVATE);
            long currentVersion = 1;
            try {
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
                    currentVersion = getPackageManager().getPackageInfo(getPackageName(), 0).getLongVersionCode();
                } else {
                    currentVersion = getPackageManager().getPackageInfo(getPackageName(), 0).versionCode;
                }
            } catch (PackageManager.NameNotFoundException ignored) {}
            long extractedVersion = prefs.getLong("extracted_version", -1);

            if (!wwwDir.exists() || extractedVersion != currentVersion) {
                copyAssetFolder(getAssets(), "www", wwwDir);
                prefs.edit().putLong("extracted_version", currentVersion).apply();
            }

            // Check for OTA code updates from GitHub Release (fast timeout if offline)
            checkAndApplyOtaUpdate(wwwDir);
            setStatus("Kiryana POS شروع ہو رہا ہے...\nStarting Offline Server...");

            File phpBin = new File(getApplicationInfo().nativeLibraryDir, "libphp_cli.so");
            appendLog("PHP bin: " + phpBin.getAbsolutePath() + " exists=" + phpBin.exists() + " canExec=" + phpBin.canExecute());
            if (!phpBin.exists()) {
                showErrorScreen("PHP binary missing in APK!");
                return;
            }
            phpBin.setExecutable(true);

            // If this is a fresh install (dbFile missing/empty), try auto-restoring from persistent external backup
            tryAutoRestoreDatabase(dbFile);

            ProcessBuilder pb = new ProcessBuilder(
                    phpBin.getAbsolutePath(),
                    "-d", "session.save_path=" + tmpDir.getAbsolutePath(),
                    "-d", "sys_temp_dir=" + tmpDir.getAbsolutePath(),
                    "-d", "upload_max_filesize=64M",
                    "-d", "post_max_size=64M",
                    "-d", "display_errors=1",
                    "-S", "127.0.0.1:" + PORT,
                    "-t", wwwDir.getAbsolutePath()
            );
            Map<String, String> env = pb.environment();
            env.put("KIRYANA_DB_DRIVER", "sqlite");
            env.put("KIRYANA_SQLITE_PATH", dbFile.getAbsolutePath());
            env.put("TMPDIR", tmpDir.getAbsolutePath());
            pb.redirectErrorStream(true);

            phpProcess = pb.start();

            new Thread(() -> {
                try (BufferedReader br = new BufferedReader(new InputStreamReader(phpProcess.getInputStream()))) {
                    String line;
                    while ((line = br.readLine()) != null) {
                        appendLog(line);
                    }
                } catch (IOException ignored) {}
            }).start();

            if (waitForPort("127.0.0.1", PORT, 10000)) {
                runOnUiThread(() -> {
                    loadingLayout.setVisibility(View.GONE);
                    webView.setVisibility(View.VISIBLE);
                    webView.loadUrl(BASE_URL);
                });
            } else {
                showErrorScreen("Failed to start local PHP server on port " + PORT);
            }
        } catch (Exception e) {
            showErrorScreen("Startup error: " + e.getMessage());
        }
    }

    private boolean waitForPort(String host, int port, int timeoutMs) {
        long deadline = System.currentTimeMillis() + timeoutMs;
        while (System.currentTimeMillis() < deadline) {
            try (Socket s = new Socket()) {
                s.connect(new InetSocketAddress(host, port), 200);
                return true;
            } catch (IOException ignored) {
                try {
                    Thread.sleep(150);
                } catch (InterruptedException ie) {
                    return false;
                }
            }
        }
        return false;
    }

    private void copyAssetFolder(AssetManager assets, String assetPath, File destDir) throws IOException {
        String[] list = assets.list(assetPath);
        if (list == null || list.length == 0) {
            copyAssetFile(assets, assetPath, destDir);
            return;
        }
        if (!destDir.exists() && !destDir.mkdirs()) {
            throw new IOException("Failed to create directory: " + destDir);
        }
        for (String name : list) {
            copyAssetFolder(assets, assetPath + "/" + name, new File(destDir, name));
        }
    }

    private void copyAssetFile(AssetManager assets, String assetPath, File destFile) throws IOException {
        File parent = destFile.getParentFile();
        if (parent != null && !parent.exists()) {
            parent.mkdirs();
        }
        try (InputStream in = assets.open(assetPath);
             OutputStream out = new FileOutputStream(destFile)) {
            byte[] buf = new byte[8192];
            int len;
            while ((len = in.read(buf)) > 0) {
                out.write(buf, 0, len);
            }
        }
    }

    public void printCurrentPage() {
        PrintManager printManager = (PrintManager) getSystemService(Context.PRINT_SERVICE);
        if (printManager != null && webView != null) {
            PrintDocumentAdapter adapter = webView.createPrintDocumentAdapter("KiryanaPOS-Receipt");
            printManager.print("KiryanaPOS-Receipt", adapter, new PrintAttributes.Builder().build());
        }
    }

    private void tryAutoRestoreDatabase(File dbFile) {
        if (dbFile.exists() && dbFile.length() > 0) {
            return;
        }
        try {
            File extBackup = new File(
                    new File(Environment.getExternalStoragePublicDirectory(Environment.DIRECTORY_DOWNLOADS), BACKUP_SUBDIR),
                    BACKUP_FILENAME
            );
            if (extBackup.exists() && extBackup.canRead() && isValidSqliteFile(extBackup)) {
                try (InputStream in = new FileInputStream(extBackup);
                     OutputStream out = new FileOutputStream(dbFile)) {
                    copyStream(in, out);
                }
                appendLog("Auto-restored database from " + extBackup.getAbsolutePath());
                return;
            }
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                Uri existingUri = findMediaStoreBackupUri();
                if (existingUri != null) {
                    try (InputStream in = getContentResolver().openInputStream(existingUri)) {
                        if (in != null) {
                            byte[] header = new byte[16];
                            int n = in.read(header);
                            String sig = new String(header, 0, Math.max(0, n), StandardCharsets.US_ASCII);
                            if (n == 16 && sig.startsWith("SQLite format 3")) {
                                try (OutputStream out = new FileOutputStream(dbFile)) {
                                    out.write(header, 0, n);
                                    copyStream(in, out);
                                }
                                appendLog("Auto-restored database from MediaStore backup");
                            }
                        }
                    }
                }
            }
        } catch (Exception e) {
            appendLog("Auto-restore skipped: " + e.getMessage());
        }
    }

    private boolean isValidSqliteFile(File file) {
        if (file.length() < 16) return false;
        try (InputStream in = new FileInputStream(file)) {
            byte[] header = new byte[16];
            if (in.read(header) != 16) return false;
            return new String(header, StandardCharsets.US_ASCII).startsWith("SQLite format 3");
        } catch (IOException e) {
            return false;
        }
    }

    private Uri findMediaStoreBackupUri() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.Q) return null;
        String relPath = Environment.DIRECTORY_DOWNLOADS + "/" + BACKUP_SUBDIR + "/";
        String[] projection = { MediaStore.Downloads._ID };
        String selection = MediaStore.Downloads.DISPLAY_NAME + "=? AND " + MediaStore.Downloads.RELATIVE_PATH + "=?";
        String[] args = { BACKUP_FILENAME, relPath };
        try (android.database.Cursor cursor = getContentResolver().query(
                MediaStore.Downloads.EXTERNAL_CONTENT_URI, projection, selection, args, null)) {
            if (cursor != null && cursor.moveToFirst()) {
                long id = cursor.getLong(0);
                return android.content.ContentUris.withAppendedId(MediaStore.Downloads.EXTERNAL_CONTENT_URI, id);
            }
        } catch (Exception ignored) {}
        return null;
    }

    private void autoBackupDatabaseAsync() {
        new Thread(() -> {
            File dbFile = new File(getFilesDir(), "kiryana.db");
            if (!dbFile.exists() || dbFile.length() == 0) return;

            File phpBin = new File(getApplicationInfo().nativeLibraryDir, "libphp_cli.so");
            if (phpBin.exists() && phpBin.canExecute()) {
                try {
                    Process p = new ProcessBuilder(
                            phpBin.getAbsolutePath(),
                            "-r",
                            "try { $pdo = new PDO('sqlite:' . $argv[1]); $pdo->exec('PRAGMA busy_timeout = 2000; PRAGMA wal_checkpoint(TRUNCATE);'); } catch (Throwable $e) {}",
                            dbFile.getAbsolutePath()
                    ).start();
                    p.waitFor();
                } catch (Exception ignored) {}
            }

            try (InputStream in = new FileInputStream(dbFile)) {
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                    Uri uri = findMediaStoreBackupUri();
                    if (uri == null) {
                        ContentValues values = new ContentValues();
                        values.put(MediaStore.Downloads.DISPLAY_NAME, BACKUP_FILENAME);
                        values.put(MediaStore.Downloads.MIME_TYPE, "application/octet-stream");
                        values.put(MediaStore.Downloads.RELATIVE_PATH, Environment.DIRECTORY_DOWNLOADS + "/" + BACKUP_SUBDIR);
                        uri = getContentResolver().insert(MediaStore.Downloads.EXTERNAL_CONTENT_URI, values);
                    }
                    if (uri != null) {
                        try (OutputStream out = getContentResolver().openOutputStream(uri, "wt")) {
                            if (out != null) copyStream(in, out);
                        }
                    }
                } else {
                    File dir = new File(Environment.getExternalStoragePublicDirectory(Environment.DIRECTORY_DOWNLOADS), BACKUP_SUBDIR);
                    if (!dir.exists()) dir.mkdirs();
                    try (OutputStream out = new FileOutputStream(new File(dir, BACKUP_FILENAME), false)) {
                        copyStream(in, out);
                    }
                }
            } catch (Exception e) {
                appendLog("Auto-backup error: " + e.getMessage());
            }
        }).start();
    }

    @Override
    protected void onStop() {
        super.onStop();
        autoBackupDatabaseAsync();
    }

    @Override
    public void onBackPressed() {
        if (webView != null && webView.canGoBack()) {
            webView.goBack();
        } else {
            super.onBackPressed();
        }
    }

    @Override
    protected void onDestroy() {
        if (phpProcess != null) {
            phpProcess.destroy();
            phpProcess = null;
        }
        super.onDestroy();
    }
}
