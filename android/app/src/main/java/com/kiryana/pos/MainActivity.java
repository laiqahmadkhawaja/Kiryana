package com.kiryana.pos;

import android.annotation.SuppressLint;
import android.content.Context;
import android.content.SharedPreferences;
import android.content.pm.PackageManager;
import android.content.res.AssetManager;
import android.os.Build;
import android.os.Bundle;
import android.print.PrintAttributes;
import android.print.PrintDocumentAdapter;
import android.print.PrintManager;
import android.view.Gravity;
import android.view.View;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.FrameLayout;
import android.widget.LinearLayout;
import android.widget.ProgressBar;
import android.widget.ScrollView;
import android.widget.TextView;

import androidx.appcompat.app.AppCompatActivity;

import java.io.BufferedReader;
import java.io.File;
import java.io.FileOutputStream;
import java.io.IOException;
import java.io.InputStream;
import java.io.InputStreamReader;
import java.io.OutputStream;
import java.net.InetSocketAddress;
import java.net.Socket;
import java.util.Map;

public class MainActivity extends AppCompatActivity {

    private static final int PORT = 18080;
    private static final String BASE_URL = "http://127.0.0.1:" + PORT + "/";
    private WebView webView;
    private LinearLayout loadingLayout;
    private TextView loadingText;
    private Process phpProcess;
    private final StringBuilder phpLog = new StringBuilder();

    @SuppressLint("SetJavaScriptEnabled")
    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);

        FrameLayout root = new FrameLayout(this);

        webView = new WebView(this);
        webView.setVisibility(View.GONE);
        WebSettings settings = webView.getSettings();
        settings.setJavaScriptEnabled(true);
        settings.setDomStorageEnabled(true);
        settings.setAllowFileAccess(true);
        settings.setJavaScriptCanOpenWindowsAutomatically(true);
        settings.setSupportMultipleWindows(false);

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

        webView.setWebChromeClient(new WebChromeClient());
        root.addView(webView, new FrameLayout.LayoutParams(
                FrameLayout.LayoutParams.MATCH_PARENT,
                FrameLayout.LayoutParams.MATCH_PARENT));

        // Loading overlay
        loadingLayout = new LinearLayout(this);
        loadingLayout.setOrientation(LinearLayout.VERTICAL);
        loadingLayout.setGravity(Gravity.CENTER);
        loadingLayout.setBackgroundColor(0xFFF8FAFC);

        ProgressBar pb = new ProgressBar(this);
        loadingLayout.addView(pb);

        loadingText = new TextView(this);
        loadingText.setText("Kiryana POS شروع ہو رہا ہے...\nStarting Offline Server...");
        loadingText.setGravity(Gravity.CENTER);
        loadingText.setPadding(32, 24, 32, 0);
        loadingText.setTextSize(16f);
        loadingLayout.addView(loadingText);

        root.addView(loadingLayout, new FrameLayout.LayoutParams(
                FrameLayout.LayoutParams.MATCH_PARENT,
                FrameLayout.LayoutParams.MATCH_PARENT));

        setContentView(root);

        new Thread(this::bootOfflineServer).start();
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

            File phpBin = new File(getApplicationInfo().nativeLibraryDir, "libphp_cli.so");
            appendLog("PHP bin: " + phpBin.getAbsolutePath() + " exists=" + phpBin.exists() + " canExec=" + phpBin.canExecute());
            if (!phpBin.exists()) {
                showErrorScreen("PHP binary missing in APK!");
                return;
            }
            phpBin.setExecutable(true);

            ProcessBuilder pb = new ProcessBuilder(
                    phpBin.getAbsolutePath(),
                    "-d", "session.save_path=" + tmpDir.getAbsolutePath(),
                    "-d", "sys_temp_dir=" + tmpDir.getAbsolutePath(),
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
