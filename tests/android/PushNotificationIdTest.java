package com.zulors.app;

import org.junit.Test;

import java.util.HashMap;
import java.util.Map;

import static org.junit.Assert.assertNotEquals;
import static org.junit.Assert.assertEquals;

public class PushNotificationIdTest {
    @Test public void eachMessageInAChatGetsItsOwnNotificationId() {
        Map<String, String> first = new HashMap<>();
        first.put("chat_id", "same-chat");
        first.put("message_id", "message-101");

        Map<String, String> second = new HashMap<>();
        second.put("chat_id", "same-chat");
        second.put("message_id", "message-102");

        assertNotEquals(
            ZulorsFirebaseMessagingService.buildNotificationId(first, true),
            ZulorsFirebaseMessagingService.buildNotificationId(second, true)
        );
    }

    @Test public void duplicateDeliveryOfOneMessageKeepsTheSameNotificationId() {
        Map<String, String> message = new HashMap<>();
        message.put("chat_id", "same-chat");
        message.put("message_id", "message-101");

        int notificationId = ZulorsFirebaseMessagingService.buildNotificationId(message, true);

        assertEquals(notificationId, ZulorsFirebaseMessagingService.buildNotificationId(message, true));
    }
}
