mod token;

use std::{
    collections::HashMap,
    sync::{
        atomic::{AtomicUsize, Ordering},
        Arc, Mutex,
    },
    time::{Duration, SystemTime, UNIX_EPOCH},
};

use axum::{
    extract::{
        ws::{Message, WebSocket, WebSocketUpgrade},
        Query, State,
    },
    http::StatusCode,
    response::IntoResponse,
    routing::get,
    Router,
};
use futures_util::{SinkExt, StreamExt};
use serde::Deserialize;
use tokio::sync::broadcast;
use tracing::{info, warn};

use token::{Claims, Secret};

const CHANNEL: &str = "proctor:events";
const PING_EVERY: Duration = Duration::from_secs(25);
// Proctors periodically re-receive the presence snapshot: a lagged broadcast
// (or a dropped frame) would otherwise leave a stale "online" on the dashboard.
const PRESENCE_EVERY: Duration = Duration::from_secs(60);
const MAX_FRAME_BYTES: usize = 4096;
// tungstenite defaults to 128 KiB per socket; frames here are tiny.
const SOCKET_BUFFER_BYTES: usize = 8 * 1024;
const BROADCAST_BACKLOG: usize = 4096;

pub struct Event {
    attempt_id: Option<i64>,
    assessment_id: Option<i64>,
    user_id: Option<i64>,
    school_id: Option<i64>,
    students_only: bool,
    raw: String,
}

#[derive(Deserialize)]
struct EventIds {
    attempt_id: Option<i64>,
    assessment_id: Option<i64>,
    user_id: Option<i64>,
    school_id: Option<i64>,
    audience: Option<String>,
}

impl Event {
    fn parse(raw: String) -> Option<Self> {
        let ids: EventIds = serde_json::from_str(&raw).ok()?;
        let students_only = ids.audience.as_deref() == Some("students");
        Some(Self { attempt_id: ids.attempt_id, assessment_id: ids.assessment_id, user_id: ids.user_id, school_id: ids.school_id, students_only, raw })
    }
}

#[derive(Clone)]
struct AppState {
    secret: Arc<Secret>,
    events: broadcast::Sender<Arc<Event>>,
    connections: Arc<AtomicUsize>,
    max_connections: usize,
    presence: Arc<Mutex<HashMap<i64, PresenceEntry>>>,
}

#[derive(Deserialize)]
struct WsQuery {
    token: String,
}

#[tokio::main(flavor = "multi_thread", worker_threads = 2)]
async fn main() -> Result<(), Box<dyn std::error::Error>> {
    tracing_subscriber::fmt().init();

    let key = std::env::var("PROCTOR_SECRET")?;
    let secret = Secret::new(&key).ok_or("PROCTOR_SECRET must be at least 32 characters")?;
    let bind = std::env::var("PROCTOR_BIND").unwrap_or_else(|_| "127.0.0.1:8090".into());
    let redis_url = std::env::var("PROCTOR_REDIS_URL").unwrap_or_else(|_| "redis://127.0.0.1:6379/0".into());
    let max_connections = std::env::var("PROCTOR_MAX_CONNECTIONS")
        .ok()
        .and_then(|v| v.parse().ok())
        .unwrap_or(12_000);

    let (events, _) = broadcast::channel(BROADCAST_BACKLOG);
    tokio::spawn(relay_redis(redis_url, events.clone()));

    let state = AppState {
        secret: Arc::new(secret),
        events,
        connections: Arc::new(AtomicUsize::new(0)),
        max_connections,
        presence: Arc::new(Mutex::new(HashMap::new())),
    };

    let app = Router::new()
        .route("/ws", get(ws_handler))
        .route("/healthz", get(|| async { "ok" }))
        .with_state(state);

    let listener = tokio::net::TcpListener::bind(&bind).await?;
    info!("proctor listening on {bind}");
    axum::serve(listener, app).await?;
    Ok(())
}

async fn relay_redis(url: String, tx: broadcast::Sender<Arc<Event>>) {
    loop {
        if let Err(e) = relay_once(&url, &tx).await {
            warn!("redis relay stopped: {e}; retrying in 2s");
        }
        tokio::time::sleep(Duration::from_secs(2)).await;
    }
}

async fn relay_once(url: &str, tx: &broadcast::Sender<Arc<Event>>) -> redis::RedisResult<()> {
    let client = redis::Client::open(url)?;
    let mut pubsub = client.get_async_pubsub().await?;
    pubsub.subscribe(CHANNEL).await?;
    info!("subscribed to {CHANNEL}");

    let mut messages = std::pin::pin!(pubsub.on_message());
    while let Some(msg) = messages.next().await {
        let Ok(raw) = msg.get_payload::<String>() else { continue };
        if let Some(event) = Event::parse(raw) {
            // no connected clients is not an error
            let _ = tx.send(Arc::new(event));
        }
    }
    Ok(())
}

async fn ws_handler(
    ws: WebSocketUpgrade,
    Query(query): Query<WsQuery>,
    State(state): State<AppState>,
) -> impl IntoResponse {
    let Ok(claims) = state.secret.verify(&query.token, now_unix()) else {
        return StatusCode::UNAUTHORIZED.into_response();
    };
    // Reserve a slot for the whole handshake attempt, not just the live
    // session. axum 0.8 never invokes the on_upgrade callback when the
    // handshake fails or is abandoned mid-flight (a client that stalls or
    // vanishes before finishing the upgrade) — it drops the never-called
    // callback instead. ConnSlot moves into the callback, so the slot is
    // released on every outcome instead of leaking until restart; repeated
    // abandoned handshakes can no longer exhaust PROCTOR_MAX_CONNECTIONS.
    let Some(slot) = ConnSlot::reserve(&state) else {
        return StatusCode::SERVICE_UNAVAILABLE.into_response();
    };

    let rx = state.events.subscribe();
    ws.max_message_size(MAX_FRAME_BYTES)
        .read_buffer_size(SOCKET_BUFFER_BYTES)
        .write_buffer_size(SOCKET_BUFFER_BYTES)
        .on_failed_upgrade(|e| warn!("ws handshake failed: {e}"))
        .on_upgrade(move |socket| async move {
            serve(socket, claims, rx, state).await;
            // session over: release the reserved slot
            drop(slot);
        })
        .into_response()
}

/// One reserved WS connection slot.
///
/// Invariant: every handshake attempt that reserves a slot releases it
/// exactly once, whatever the outcome. `ws_handler` moves the guard into the
/// `on_upgrade` callback: on a completed handshake the callback runs and the
/// guard is dropped when the session future finishes; on a failed or
/// abandoned handshake axum drops the uncalled callback, dropping the guard
/// with it. The decrement therefore happens exactly once either way.
struct ConnSlot(Arc<AtomicUsize>);

impl ConnSlot {
    /// Reserve one slot, or `None` when the service is at its connection
    /// limit (the 503 path in `ws_handler`).
    fn reserve(state: &AppState) -> Option<Self> {
        if state.connections.fetch_add(1, Ordering::AcqRel) >= state.max_connections {
            state.connections.fetch_sub(1, Ordering::AcqRel);
            return None;
        }
        Some(Self(state.connections.clone()))
    }
}

impl Drop for ConnSlot {
    fn drop(&mut self) {
        self.0.fetch_sub(1, Ordering::AcqRel);
    }
}

/// Live presence of connected student clients, keyed by attempt id.
///
/// Presence is advisory: it only tells proctors whether a student's socket is
/// attached right now. Every mutation happens under the (short) mutex and the
/// resulting event is broadcast after the lock is released — the mutex is
/// never held across an `.await`.
struct PresenceEntry {
    assessment_id: Option<i64>,
    connections: usize,
}

type PresenceMap = Arc<Mutex<HashMap<i64, PresenceEntry>>>;

fn presence_event(attempt_id: i64, assessment_id: Option<i64>, online: bool, at: u64) -> Event {
    let raw = serde_json::json!({
        "type": "presence",
        "attempt_id": attempt_id,
        "assessment_id": assessment_id,
        "online": online,
        "at": at,
    })
    .to_string();
    Event { attempt_id: Some(attempt_id), assessment_id, user_id: None, school_id: None, students_only: false, raw }
}

/// Register one student connection. Returns the `online` event only for the
/// first connection of that attempt (duplicate sockets stay silent).
fn presence_register(map: &Mutex<HashMap<i64, PresenceEntry>>, attempt_id: i64, assessment_id: Option<i64>) -> Option<Event> {
    let mut guard = map.lock().unwrap_or_else(|e| e.into_inner());
    let at = now_unix();
    let entry = guard
        .entry(attempt_id)
        .or_insert(PresenceEntry { assessment_id, connections: 0 });
    // an attempt can switch exam only across a reconnect; keep the newest
    if assessment_id.is_some() {
        entry.assessment_id = assessment_id;
    }
    entry.connections += 1;
    if entry.connections == 1 {
        Some(presence_event(attempt_id, entry.assessment_id, true, at))
    } else {
        None
    }
}

/// Release one student connection. Returns the `offline` event only when the
/// last connection of that attempt goes away; the entry is removed then.
fn presence_unregister(map: &Mutex<HashMap<i64, PresenceEntry>>, attempt_id: i64) -> Option<Event> {
    let mut guard = map.lock().unwrap_or_else(|e| e.into_inner());
    let entry = guard.get_mut(&attempt_id)?;
    if entry.connections > 1 {
        entry.connections -= 1;
        return None;
    }
    let entry = guard.remove(&attempt_id)?;
    Some(presence_event(attempt_id, entry.assessment_id, false, now_unix()))
}

/// One-frame snapshot for a proctor that just connected: every online attempt
/// its claims cover, so a dashboard opened after the students still renders.
fn presence_snapshot(map: &Mutex<HashMap<i64, PresenceEntry>>, claims: &Claims) -> String {
    let guard = map.lock().unwrap_or_else(|e| e.into_inner());
    let online: Vec<serde_json::Value> = guard
        .iter()
        .filter(|(id, e)| claims.covers(Some(**id), e.assessment_id, None, None, false))
        .map(|(id, e)| serde_json::json!({ "attempt_id": id, "assessment_id": e.assessment_id }))
        .collect();
    serde_json::json!({ "type": "presence_snapshot", "online": online }).to_string()
}

/// Held for the lifetime of one student socket; its `Drop` is the single
/// place that publishes `offline`, so every exit path (close, error, lagged,
/// token expiry, task cancellation) unregisters exactly once.
struct PresenceGuard {
    map: PresenceMap,
    attempt_id: i64,
    events: broadcast::Sender<Arc<Event>>,
}

impl Drop for PresenceGuard {
    fn drop(&mut self) {
        if let Some(event) = presence_unregister(&self.map, self.attempt_id) {
            let _ = self.events.send(Arc::new(event));
        }
    }
}

async fn serve(
    socket: WebSocket,
    claims: Claims,
    mut rx: broadcast::Receiver<Arc<Event>>,
    state: AppState,
) {
    let (mut tx, mut inbound) = socket.split();
    let mut ping = tokio::time::interval(PING_EVERY);
    let mut presence_tick = tokio::time::interval(PRESENCE_EVERY);
    // the interval's first tick is immediate; the initial snapshot below
    // already covers it, so consume it and start the 60 s cadence from there
    presence_tick.tick().await;

    if claims.att.is_none() {
        // Proctor: one snapshot frame before the relay starts.
        let snapshot = presence_snapshot(&state.presence, &claims);
        if tx.send(Message::Text(snapshot.into())).await.is_err() {
            return;
        }
    }

    // Student: register and hold the guard for the whole session.
    let _presence = claims.att.map(|attempt_id| {
        if let Some(event) = presence_register(&state.presence, attempt_id, claims.ass) {
            let _ = state.events.send(Arc::new(event));
        }
        PresenceGuard { map: state.presence.clone(), attempt_id, events: state.events.clone() }
    });

    loop {
        tokio::select! {
            event = rx.recv() => match event {
                Ok(e) if claims.covers(e.attempt_id, e.assessment_id, e.user_id, e.school_id, e.students_only) => {
                    if tx.send(Message::Text(e.raw.clone().into())).await.is_err() {
                        break;
                    }
                }
                Ok(_) => {}
                // this client fell behind; it re-syncs from the Laravel snapshot
                Err(broadcast::error::RecvError::Lagged(_)) => {
                    if tx.send(Message::Text(r#"{"type":"resync"}"#.into())).await.is_err() {
                        break;
                    }
                }
                Err(broadcast::error::RecvError::Closed) => break,
            },
            _ = ping.tick() => {
                if claims.expired(now_unix()) || tx.send(Message::Ping(Default::default())).await.is_err() {
                    break;
                }
            }
            // Proctors only: re-send the snapshot so a missed presence frame
            // cannot leave a stale entry on the dashboard for long.
            _ = presence_tick.tick(), if claims.att.is_none() => {
                let snapshot = presence_snapshot(&state.presence, &claims);
                if tx.send(Message::Text(snapshot.into())).await.is_err() {
                    break;
                }
            }
            frame = inbound.next() => match frame {
                None | Some(Err(_)) | Some(Ok(Message::Close(_))) => break,
                Some(Ok(_)) => {}
            },
        }
    }
}

fn now_unix() -> u64 {
    SystemTime::now().duration_since(UNIX_EPOCH).map(|d| d.as_secs()).unwrap_or(0)
}

#[cfg(test)]
mod tests {
    use super::*;

    // A full end-to-end "abandoned handshake" test is not practical here: the
    // leak depends on axum/hyper dropping the upgrade task mid-flight, which
    // needs a real socket and cannot be driven deterministically offline. The
    // tests below pin the ConnSlot mechanics that make the handler leak-free:
    // the slot is released both when the callback runs to completion and when
    // the callback is dropped uncalled (axum's failed/abandoned-handshake
    // path), and the 503-at-limit path does not itself hold a slot.

    fn test_state(max: usize) -> (AppState, Arc<AtomicUsize>) {
        let connections = Arc::new(AtomicUsize::new(0));
        let (events, _) = broadcast::channel(BROADCAST_BACKLOG);
        let state = AppState {
            secret: Arc::new(Secret::new("0123456789abcdef0123456789abcdef").unwrap()),
            events,
            max_connections: max,
            connections: connections.clone(),
            presence: Arc::new(Mutex::new(HashMap::new())),
        };
        (state, connections)
    }

    fn presence_map() -> Arc<Mutex<HashMap<i64, PresenceEntry>>> {
        Arc::new(Mutex::new(HashMap::new()))
    }

    fn proctor_claims(asm: Vec<i64>, sch: Option<i64>) -> Claims {
        Claims { sub: 1, exp: 4_102_444_800, att: None, asm, ass: None, sch }
    }

    fn decode(event: &Event) -> serde_json::Value {
        serde_json::from_str(&event.raw).expect("presence event is valid JSON")
    }

    #[test]
    fn presence_register_emits_online_only_on_first_connect() {
        let map = presence_map();

        let first = presence_register(&map, 5, Some(9)).expect("first connect emits online");
        let json = decode(&first);
        assert_eq!(json["type"], "presence");
        assert_eq!(json["attempt_id"], 5);
        assert_eq!(json["assessment_id"], 9);
        assert_eq!(json["online"], true);
        assert!(json["at"].as_u64().unwrap() > 0);
        assert_eq!(first.attempt_id, Some(5));
        assert_eq!(first.assessment_id, Some(9));
        assert!(first.user_id.is_none() && first.school_id.is_none() && !first.students_only);

        assert!(presence_register(&map, 5, Some(9)).is_none(), "second socket of the same attempt stays silent");
        assert_eq!(map.lock().unwrap().get(&5).unwrap().connections, 2);
    }

    #[test]
    fn presence_unregister_emits_offline_only_on_last_disconnect() {
        let map = presence_map();
        assert!(presence_register(&map, 5, Some(9)).is_some());
        assert!(presence_register(&map, 5, Some(9)).is_none());

        assert!(presence_unregister(&map, 5).is_none(), "one of two sockets leaving keeps presence online");
        assert_eq!(map.lock().unwrap().get(&5).unwrap().connections, 1);

        let last = presence_unregister(&map, 5).expect("last disconnect emits offline");
        let json = decode(&last);
        assert_eq!(json["type"], "presence");
        assert_eq!(json["online"], false);
        assert_eq!(json["attempt_id"], 5);
        assert_eq!(json["assessment_id"], 9);
        assert!(map.lock().unwrap().is_empty(), "last disconnect removes the entry");

        assert!(presence_unregister(&map, 5).is_none(), "unknown attempt is a no-op");
    }

    #[test]
    fn presence_guard_drop_broadcasts_offline_after_the_last_socket() {
        let map = presence_map();
        let (events, mut rx) = broadcast::channel(BROADCAST_BACKLOG);
        assert!(presence_register(&map, 5, Some(9)).is_some());

        {
            let _guard = PresenceGuard { map: map.clone(), attempt_id: 5, events: events.clone() };
        }
        let event = rx.try_recv().expect("guard drop broadcasts offline");
        assert_eq!(decode(&event)["online"], false);
        assert!(map.lock().unwrap().is_empty());
    }

    #[test]
    fn presence_snapshot_filters_by_claims_and_is_valid_json() {
        let map = presence_map();
        assert!(presence_register(&map, 5, Some(9)).is_some());
        assert!(presence_register(&map, 6, Some(8)).is_some());

        // staff scoped to exam 9 sees only attempt 5
        let snapshot = presence_snapshot(&map, &proctor_claims(vec![9], None));
        let json: serde_json::Value = serde_json::from_str(&snapshot).expect("snapshot is valid JSON");
        assert_eq!(json["type"], "presence_snapshot");
        let online = json["online"].as_array().expect("online array");
        assert_eq!(online.len(), 1);
        assert_eq!(online[0]["attempt_id"], 5);
        assert_eq!(online[0]["assessment_id"], 9);

        // school scope is not represented in the event's school_id, so a
        // school-only proctor sees nothing from the snapshot
        let school_only = presence_snapshot(&map, &proctor_claims(vec![], Some(3)));
        let json: serde_json::Value = serde_json::from_str(&school_only).unwrap();
        assert_eq!(json["online"].as_array().unwrap().len(), 0);

        // a student token never asks for a snapshot; when it does, it only
        // gets its own attempt
        let student = Claims { sub: 7, exp: 4_102_444_800, att: Some(5), asm: vec![9], ass: Some(9), sch: None };
        let own = presence_snapshot(&map, &student);
        let json: serde_json::Value = serde_json::from_str(&own).unwrap();
        assert_eq!(json["online"].as_array().unwrap().len(), 1);
    }

    #[test]
    fn presence_snapshot_is_empty_when_nobody_is_online() {
        let map = presence_map();
        let json: serde_json::Value =
            serde_json::from_str(&presence_snapshot(&map, &proctor_claims(vec![9], None))).unwrap();
        assert_eq!(json["type"], "presence_snapshot");
        assert!(json["online"].as_array().unwrap().is_empty());
    }

    #[test]
    fn presence_snapshot_tracks_register_and_unregister() {
        // The 60 s proctor refresh reuses `presence_snapshot`, so it must
        // reflect the live map rather than a boot-time copy.
        let map = presence_map();
        let claims = proctor_claims(vec![9], None);

        let empty: serde_json::Value =
            serde_json::from_str(&presence_snapshot(&map, &claims)).expect("snapshot is valid JSON");
        assert!(empty["online"].as_array().unwrap().is_empty());

        assert!(presence_register(&map, 5, Some(9)).is_some());
        let after_register: serde_json::Value = serde_json::from_str(&presence_snapshot(&map, &claims)).unwrap();
        assert_eq!(after_register["type"], "presence_snapshot");
        let online = after_register["online"].as_array().unwrap();
        assert_eq!(online.len(), 1);
        assert_eq!(online[0]["attempt_id"], 5);

        assert!(presence_unregister(&map, 5).is_some());
        let after_unregister: serde_json::Value =
            serde_json::from_str(&presence_snapshot(&map, &claims)).unwrap();
        assert!(
            after_unregister["online"].as_array().unwrap().is_empty(),
            "snapshot after unregister must not report the attempt as online"
        );
    }

    #[test]
    fn reserve_refuses_at_capacity_without_leaking_a_slot() {
        let (state, connections) = test_state(1);

        let first = ConnSlot::reserve(&state);
        assert!(first.is_some(), "first client gets the only slot");
        assert_eq!(connections.load(Ordering::Acquire), 1);

        // at the limit the next attempt is refused (ws_handler returns 503)
        // and must not leave a slot behind
        assert!(ConnSlot::reserve(&state).is_none());
        assert_eq!(connections.load(Ordering::Acquire), 1, "refused reservation leaked a slot");

        drop(first);
        assert!(ConnSlot::reserve(&state).is_some(), "released slot is reusable");
    }

    #[test]
    fn abandoned_handshake_releases_its_slot() {
        // axum 0.8 drops the never-invoked on_upgrade callback when the
        // handshake fails or is abandoned; the ConnSlot captured by the
        // closure must be released by that drop.
        let connections = Arc::new(AtomicUsize::new(0));
        connections.fetch_add(1, Ordering::AcqRel); // ws_handler reserved a slot

        let on_upgrade = {
            let slot = ConnSlot(connections.clone());
            move |_socket: ()| async move { drop(slot) }
        };
        assert_eq!(connections.load(Ordering::Acquire), 1);

        drop(on_upgrade); // handshake abandoned: callback dropped uncalled
        assert_eq!(connections.load(Ordering::Acquire), 0, "abandoned handshake leaked its slot");
    }

    #[test]
    fn slot_is_held_for_the_session_and_released_afterwards() {
        let connections = Arc::new(AtomicUsize::new(0));
        connections.fetch_add(1, Ordering::AcqRel);

        let on_upgrade = {
            let slot = ConnSlot(connections.clone());
            move |_socket: ()| async move { drop(slot) }
        };
        let session = on_upgrade(());
        assert_eq!(connections.load(Ordering::Acquire), 1, "slot must be held while the session runs");

        tokio::runtime::Builder::new_current_thread()
            .build()
            .unwrap()
            .block_on(session);
        assert_eq!(connections.load(Ordering::Acquire), 0, "finished session must release its slot");
    }
}
