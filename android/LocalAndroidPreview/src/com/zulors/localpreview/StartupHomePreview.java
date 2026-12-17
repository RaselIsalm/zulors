package com.zulors.app;

import android.content.Context;
import android.content.SharedPreferences;
import android.graphics.Color;
import android.view.Gravity;
import android.view.View;
import android.view.ViewGroup;
import android.widget.Button;
import android.widget.LinearLayout;
import android.widget.ScrollView;
import android.widget.TextView;
import java.util.function.Consumer;
import org.json.JSONArray;
import org.json.JSONObject;

final class StartupHomePreview {
    private static final String PREFS = "zulors_home_preview_v1";
    private static final long MAX_AGE_MS = 24 * 60 * 60 * 1000L;
    private final Context context;
    private final SharedPreferences preferences;

    StartupHomePreview(Context context) {
        this.context = context;
        this.preferences = context.getSharedPreferences(PREFS, Context.MODE_PRIVATE);
    }

    void clear() {
        preferences.edit().clear().apply();
    }

    boolean belongsTo(String viewer) {
        try {
            JSONObject snapshot = new JSONObject(preferences.getString("snapshot", "{}"));
            return viewer != null && !viewer.isEmpty() && viewer.equals(snapshot.optString("viewer"));
        } catch (Exception ignored) {
            return false;
        }
    }

    void remember(String payload) {
        if (payload == null || payload.length() > 12000) return;
        try {
            JSONObject source = new JSONObject(payload);
            String viewer = source.optString("viewer", "");
            long timestamp = source.optLong("timestamp", 0);
            JSONArray posts = source.optJSONArray("posts");
            if (!viewer.matches("[0-9]{1,20}") || !validAge(timestamp) || posts == null) return;

            JSONArray safePosts = new JSONArray();
            for (int i = 0; i < Math.min(4, posts.length()); i++) {
                JSONObject post = posts.optJSONObject(i);
                if (post == null) continue;
                String hash = post.optString("hash", "");
                String description = post.optString("text", "").trim();
                if (!hash.matches("[a-zA-Z0-9_-]{1,100}") || description.isEmpty()) continue;
                JSONObject safe = new JSONObject();
                safe.put("hash", hash);
                safe.put("author", bounded(post.optString("author", ""), 80));
                safe.put("text", bounded(description, 500));
                safePosts.put(safe);
            }

            JSONObject snapshot = new JSONObject();
            snapshot.put("viewer", viewer);
            snapshot.put("timestamp", timestamp);
            snapshot.put("posts", safePosts);
            snapshot.put("dark", source.optBoolean("dark", false));
            preferences.edit().putString("snapshot", snapshot.toString()).apply();
        } catch (Exception ignored) {
            // An optional startup preview must never prevent opening the app.
        }
    }

    private static boolean validAge(long timestamp) {
        long age = System.currentTimeMillis() - timestamp;
        return timestamp > 0 && age >= 0 && age <= MAX_AGE_MS;
    }

    private static String bounded(String text, int maxLength) {
        return text.length() > maxLength ? text.substring(0, maxLength) : text;
    }

    View create(Consumer<String> navigate) {
        try {
            JSONObject snapshot = new JSONObject(preferences.getString("snapshot", "{}"));
            JSONArray posts = snapshot.optJSONArray("posts");
            if (!validAge(snapshot.optLong("timestamp", 0)) || posts == null || posts.length() == 0) return null;

            boolean dark = snapshot.optBoolean("dark");
            int textColor = dark ? Color.WHITE : 0xff18181b;
            int background = dark ? 0xff111111 : Color.WHITE;
            LinearLayout column = new LinearLayout(context);
            column.setOrientation(LinearLayout.VERTICAL);
            column.setBackgroundColor(background);
            column.setPadding(dp(16), dp(44), dp(16), dp(28));
            column.addView(label("Zulors", 24, textColor));
            column.addView(label("Saved Home feed", 13, dark ? 0xffb5b5b5 : 0xff626262));

            ScrollView scroll = new ScrollView(context);
            LinearLayout cards = new LinearLayout(context);
            cards.setOrientation(LinearLayout.VERTICAL);
            for (int i = 0; i < posts.length(); i++) {
                JSONObject post = posts.getJSONObject(i);
                LinearLayout card = new LinearLayout(context);
                card.setOrientation(LinearLayout.VERTICAL);
                card.setPadding(0, dp(14), 0, dp(14));
                card.addView(label(post.optString("author"), 15, textColor));
                card.addView(label(post.getString("text"), 16, textColor));
                String route = "/publication/" + post.getString("hash");
                card.setOnClickListener(view -> navigate.accept(route));
                card.setFocusable(true);
                cards.addView(card);
                View divider = new View(context);
                divider.setBackgroundColor(dark ? 0xff383838 : 0xffe5e5e5);
                cards.addView(divider, new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, dp(1)));
            }
            scroll.addView(cards);
            column.addView(scroll, new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, 0, 1));

            LinearLayout navigation = new LinearLayout(context);
            navigation.setGravity(Gravity.CENTER);
            addAction(navigation, "Home", "/", navigate);
            addAction(navigation, "Explore", "/explore/posts", navigate);
            addAction(navigation, "Messenger", "/messenger/inbox", navigate);
            column.addView(navigation);
            return column;
        } catch (Exception ignored) {
            return null;
        }
    }

    private void addAction(LinearLayout row, String label, String route, Consumer<String> navigate) {
        Button button = new Button(context);
        button.setText(label);
        button.setAllCaps(false);
        button.setOnClickListener(view -> navigate.accept(route));
        row.addView(button, new LinearLayout.LayoutParams(0, dp(48), 1));
    }

    private TextView label(String text, int size, int color) {
        TextView label = new TextView(context);
        label.setText(text);
        label.setTextSize(size);
        label.setTextColor(color);
        label.setPadding(0, dp(4), 0, dp(4));
        return label;
    }

    private int dp(int value) {
        return Math.round(value * context.getResources().getDisplayMetrics().density);
    }
}
