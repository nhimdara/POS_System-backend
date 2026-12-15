import { createRealtime, rawSql } from "@neon/realtime/server";

const url = process.env.NEON_REALTIME_URL;
const secret = process.env.NEON_REALTIME_SECRET;
const db = process.env.NEON_DB_NAME || "neondb";

if (!url || !secret) {
  console.error("Missing NEON_REALTIME_URL or NEON_REALTIME_SECRET in environment");
  process.exit(1);
}

const realtime = createRealtime({
  url,
  secret,
  db,
});

const query = rawSql(
  "SELECT id, order_number, status, total_usd, created_at FROM live_orders ORDER BY id DESC LIMIT 20"
);

console.log("Sealing query on server and subscribing to Neon Realtime...");
const subscription = await realtime.subscribe(query);

let initialSeen = false;
let updatesSeen = 0;
const maxUpdates = Number(process.env.MAX_UPDATES || 0);

subscription.onStateChange((state) => {
  if (state.status === "error") {
    console.error("Subscription error:", state.error?.message || state.error);
    realtime.close();
    process.exit(1);
  }
  console.log(`[state] ${state.status}`);
});

subscription.onChange((snapshot) => {
  if (!snapshot.data) return;

  if (!initialSeen) {
    initialSeen = true;
    console.log(`[initial] Received ${snapshot.data.length} row(s):`, JSON.stringify(snapshot.data));
    return;
  }

  updatesSeen += 1;
  console.log(`[live-update #${updatesSeen}] Received ${snapshot.data.length} row(s):`, JSON.stringify(snapshot.data));

  if (maxUpdates > 0 && updatesSeen >= maxUpdates) {
    console.log("Received expected live update(s). Closing subscription.");
    subscription.unsubscribe();
    realtime.close();
    process.exit(0);
  }
});

const timeoutMs = Number(process.env.TIMEOUT_MS || 0);
if (timeoutMs > 0) {
  setTimeout(() => {
    console.error(`Timed out after ${timeoutMs}ms waiting for live update.`);
    subscription.unsubscribe();
    realtime.close();
    process.exit(1);
  }, timeoutMs);
}

process.once("SIGINT", () => {
  subscription.unsubscribe();
  realtime.close();
  process.exit(0);
});
