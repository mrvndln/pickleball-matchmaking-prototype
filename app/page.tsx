 "use client";

 import { FormEvent, useCallback, useEffect, useMemo, useState } from "react";
 import { ApiError, apiRequest } from "./lib/api";

type Status = "Queued" | "Ongoing" | "Completed";
type Team = string[];
type PlayType = "singles" | "doubles";
type Match = {
  id: number;
  displayNumber: number;
  round: number;
  a: Team;
  b: Team;
  status: Status;
  scoreA: number;
  scoreB: number;
  startedAt?: number;
  completedAt?: number;
  durationSeconds?: number;
  winner?: "Team A" | "Team B";
  bracket?: "Winner" | "Loser" | "Final" | "Reset";
};
type PlayerRecord = { id: number; name: string };
type TenantRecord = {
  id: number;
  name: string;
  slug: string;
  subscription_plan: string;
  subscription_plan_id: number | null;
  subscription_amount: string | null;
  subscription_interval: "daily" | "weekly" | "monthly" | "yearly" | "custom" | null;
  subscription_interval_count: number | null;
  subscription_status: "trial" | "active" | "pending" | "suspended" | "expired";
  trial_ends_at: string | null;
  subscription_ends_at: string | null;
};
type SubscriptionPlanRecord = { id: number; name: string; price: string; interval: "daily" | "weekly" | "monthly" | "yearly" | "custom"; interval_count: number };
type SessionRecord = {
  id: number;
  name: string;
  status: "active" | "completed";
  format?: "tournament" | "open_play";
  play_type?: PlayType;
  public_token: string;
  completed_at: string | null;
};
type UserRecord = { id: number; name: string; email: string; is_platform_admin: boolean };
type ApiMatchRecord = {
  id: number;
  round: number;
  team_a: number[];
  team_b: number[];
  status: "queued" | "ongoing" | "completed";
  score_a: number;
  score_b: number;
  started_at: string | null;
  completed_at: string | null;
  duration_seconds: number | null;
  winner: "team_a" | "team_b" | null;
  bracket: "winner" | "loser" | "final" | "reset" | null;
};
type Page = "overview" | "players" | "matchmaking" | "games" | "queues" | "history" | "display" | "subscription";

const navItems: { id: Page; label: string; icon: string; group: string }[] = [
  { id: "overview", label: "Overview", icon: "▦", group: "WORKSPACE" },
  { id: "players", label: "Players", icon: "♙", group: "WORKSPACE" },
  { id: "matchmaking", label: "Matchmaking", icon: "⤨", group: "WORKSPACE" },
  { id: "games", label: "Game Management", icon: "▤", group: "WORKSPACE" },
  { id: "queues", label: "Winner & Loser Queues", icon: "⇄", group: "WORKSPACE" },
  { id: "history", label: "Match History", icon: "◷", group: "WORKSPACE" },
  { id: "subscription", label: "Subscription", icon: "₱", group: "WORKSPACE" },
  { id: "display", label: "Live Court Display", icon: "▣", group: "DISPLAY" },
];

function formatElapsedTime(startedAt: number, now: number) {
  const elapsedSeconds = Math.max(0, Math.floor((now - startedAt) / 1000));
  const hours = Math.floor(elapsedSeconds / 3600);
  const minutes = Math.floor((elapsedSeconds % 3600) / 60);
  const seconds = elapsedSeconds % 60;
  const clock = [minutes, seconds].map((part) => String(part).padStart(2, "0")).join(":");
  return hours ? `${String(hours).padStart(2, "0")}:${clock}` : clock;
}

function formatDuration(seconds?: number) {
  if (seconds === undefined) return "—";
  const hours = Math.floor(seconds / 3600);
  const minutes = Math.floor((seconds % 3600) / 60);
  const remainingSeconds = seconds % 60;
  const clock = [minutes, remainingSeconds].map((part) => String(part).padStart(2, "0")).join(":");
  return hours ? `${String(hours).padStart(2, "0")}:${clock}` : clock;
}

function formatFinishedAt(timestamp?: number) {
  return timestamp === undefined
    ? "—"
    : new Date(timestamp).toLocaleTimeString(undefined, { hour: "numeric", minute: "2-digit" });
}

function formatSessionCompletion(value: string | null) {
  if (!value) return "Closed";
  return new Intl.DateTimeFormat("en-PH", {
    dateStyle: "medium",
    timeStyle: "short",
    timeZone: "Asia/Manila",
  }).format(new Date(value));
}

export default function Home() {
  const [page, setPage] = useState<Page>("overview");
  const [authStatus, setAuthStatus] = useState<"checking" | "signedOut" | "ready">("checking");
  const [authEmail, setAuthEmail] = useState("");
  const [authPassword, setAuthPassword] = useState("");
  const [currentUser, setCurrentUser] = useState<UserRecord | null>(null);
  const [tenants, setTenants] = useState<TenantRecord[]>([]);
  const [tenantId, setTenantId] = useState<number | null>(null);
  const [sessions, setSessions] = useState<SessionRecord[]>([]);
  const [sessionId, setSessionId] = useState<number | null>(null);
  const [sessionName, setSessionName] = useState("Open Play");
  const [sessionFormat, setSessionFormat] = useState<SessionRecord["format"]>("tournament");
  const [playType, setPlayType] = useState<PlayType>("doubles");
  const [sessionFormatAvailable, setSessionFormatAvailable] = useState(true);
  const [playTypeAvailable, setPlayTypeAvailable] = useState(true);
  const [formatSaving, setFormatSaving] = useState(false);
  const [publicToken, setPublicToken] = useState("");
  const [workspaceLoading, setWorkspaceLoading] = useState(true);
  const [authError, setAuthError] = useState("");
  const [players, setPlayers] = useState<string[]>([]);
  const [playerRecords, setPlayerRecords] = useState<PlayerRecord[]>([]);
  const [matches, setMatches] = useState<Match[]>([]);
  const [round, setRound] = useState(0);
  const [waitingWinnerTeams, setWaitingWinnerTeams] = useState<Team[]>([]);
  const [waitingLoserTeams, setWaitingLoserTeams] = useState<Team[]>([]);
  const [newPlayer, setNewPlayer] = useState("");
  const [search, setSearch] = useState("");
  const [notice, setNotice] = useState("");
  const [lastResultMatchId, setLastResultMatchId] = useState<number | null>(null);
  const [now, setNow] = useState(() => Date.now());

  const refreshWorkspace = useCallback(async (activeTenantId: number, activeSessionId: number) => {
    const data = await apiRequest<{
      name: string;
      format?: SessionRecord["format"];
      play_type?: PlayType;
      public_token: string;
      bracket_state: { waiting_winner_teams?: number[][]; waiting_loser_teams?: number[][] } | null;
      players: PlayerRecord[];
      matches: ApiMatchRecord[];
    }>(`tenants/${activeTenantId}/sessions/${activeSessionId}`);
    const namesById = new Map(data.players.map((player) => [player.id, player.name]));
    const toTeam = (ids: number[]): Team => ids.map((id) => namesById.get(id) ?? "Unknown player");
    const mappedMatches = [...data.matches]
      .sort((a, b) => a.round - b.round || a.id - b.id)
      .map((match, index): Match => ({
        id: match.id,
        displayNumber: index + 1,
        round: match.round,
        a: toTeam(match.team_a),
        b: toTeam(match.team_b),
        status: match.status === "queued" ? "Queued" : match.status === "ongoing" ? "Ongoing" : "Completed",
        scoreA: match.score_a,
        scoreB: match.score_b,
        startedAt: match.started_at ? new Date(match.started_at).getTime() : undefined,
        completedAt: match.completed_at ? new Date(match.completed_at).getTime() : undefined,
        durationSeconds: match.duration_seconds ?? undefined,
        winner: match.winner === "team_a" ? "Team A" : match.winner === "team_b" ? "Team B" : undefined,
        bracket: match.bracket === "winner" ? "Winner" : match.bracket === "loser" ? "Loser" : match.bracket === "final" ? "Final" : match.bracket === "reset" ? "Reset" : undefined,
      }));

    setPlayers(data.players.map((player) => player.name));
    setPlayerRecords(data.players);
    setMatches(mappedMatches);
    setSessionName(data.name);
    const formatAvailable = data.format === "tournament" || data.format === "open_play";
    setSessionFormatAvailable(formatAvailable);
    setSessionFormat(data.format === "open_play" ? "open_play" : "tournament");
    const typeAvailable = data.play_type === "singles" || data.play_type === "doubles";
    setPlayTypeAvailable(typeAvailable);
    setPlayType(data.play_type === "singles" ? "singles" : "doubles");
    setPublicToken(data.public_token);
    setRound(mappedMatches.reduce((latest, match) => Math.max(latest, match.round), 0));
    setWaitingWinnerTeams((data.bracket_state?.waiting_winner_teams ?? []).map(toTeam));
    setWaitingLoserTeams((data.bracket_state?.waiting_loser_teams ?? []).map(toTeam));
    const lastResult = mappedMatches.filter((match) => match.status === "Completed")
      .sort((a, b) => (b.completedAt ?? 0) - (a.completedAt ?? 0))[0];
    const newerMatchStarted = lastResult && mappedMatches.some(
      (match) => match.status === "Ongoing" && (match.startedAt ?? 0) > (lastResult.completedAt ?? 0),
    );
    setLastResultMatchId(newerMatchStarted ? null : lastResult?.id ?? null);
  }, []);

  useEffect(() => {
    const handleAuthExpired = () => {
      setCurrentUser(null);
      setAuthStatus("signedOut");
    };
    window.addEventListener("court-flow-auth-expired", handleAuthExpired);
    return () => window.removeEventListener("court-flow-auth-expired", handleAuthExpired);
  }, []);

  useEffect(() => {
    let cancelled = false;
    apiRequest<{ user: UserRecord; tenants: TenantRecord[] }>("me")
      .then((data) => {
        if (cancelled) return;
        if (data.user.is_platform_admin) {
          window.location.replace("/admin");
          return;
        }
        setCurrentUser(data.user);
        setTenants(data.tenants);
        setTenantId(data.tenants[0]?.id ?? null);
        setAuthStatus("ready");
      })
      .catch((error: unknown) => {
        if (cancelled) return;
        if (error instanceof ApiError && error.status === 401) {
          setAuthStatus("signedOut");
          return;
        }
        setAuthError(error instanceof Error ? error.message : "Could not reach the API server.");
        setAuthStatus("signedOut");
      });

    return () => { cancelled = true; };
  }, []);

  useEffect(() => {
    if (authStatus !== "ready" || tenantId === null) return;
    let cancelled = false;
    setWorkspaceLoading(true);
    (async () => {
      try {
        const availableSessions = await apiRequest<SessionRecord[]>(`tenants/${tenantId}/sessions`);
        let session = availableSessions.find((item) => item.status === "active");
        if (!session) {
          session = await apiRequest<SessionRecord>(`tenants/${tenantId}/sessions`, {
            method: "POST",
            body: JSON.stringify({ name: "Open Play" }),
          });
          availableSessions.unshift(session);
        }
        if (cancelled) return;
        setSessions(availableSessions);
        setSessionId(session.id);
        await refreshWorkspace(tenantId, session.id);
      } catch (error) {
        if (!cancelled) setNotice(error instanceof Error ? error.message : "Could not load this workspace.");
      } finally {
        if (!cancelled) setWorkspaceLoading(false);
      }
    })();

    return () => { cancelled = true; };
  }, [authStatus, tenantId, refreshWorkspace]);

  const activeMatches = matches.filter((m) => m.status !== "Completed");
  const queuedMatches = matches.filter((m) => m.status === "Queued");
  const ongoingMatches = matches.filter((m) => m.status === "Ongoing");
  const completedMatches = matches.filter((m) => m.status === "Completed");
  const lastResultMatch = matches.find((m) => m.id === lastResultMatchId && m.status === "Completed");
  const busyPlayers = new Set(activeMatches.flatMap((m) => [...m.a, ...m.b]));
  const availablePlayers = players.filter((p) => !busyPlayers.has(p));
  const playersPerSide = playType === "singles" ? 1 : 2;
  const playersPerMatch = playersPerSide * 2;
  const sideLabel = playType === "singles" ? "PLAYER" : "TEAM";
  const bracketEntryLabel = playType === "singles" ? "players" : "teams";

  useEffect(() => {
    if (ongoingMatches.length === 0) return;
    const timerId = window.setInterval(() => setNow(Date.now()), 1000);
    return () => window.clearInterval(timerId);
  }, [ongoingMatches.length]);

  useEffect(() => {
    if (page !== "display" || tenantId === null || sessionId === null) return;
    const refreshId = window.setInterval(() => {
      refreshWorkspace(tenantId, sessionId).catch((error: unknown) => {
        setNotice(error instanceof Error ? error.message : "Live court data could not be refreshed.");
      });
    }, 4000);
    return () => window.clearInterval(refreshId);
  }, [page, tenantId, sessionId, refreshWorkspace]);

  const currentRoundMatches = matches.filter((m) => m.round === round);
  const roundComplete = currentRoundMatches.length > 0 && currentRoundMatches.every((m) => m.status === "Completed");
  const completedBracketMatches = currentRoundMatches.filter((m) => m.status === "Completed" && m.bracket !== "Final" && m.bracket !== "Reset");
  const roundWinnerTeams = completedBracketMatches.filter((m) => m.bracket !== "Loser").flatMap((m) =>
    m.winner === "Team A" ? [m.a] : m.winner === "Team B" ? [m.b] : []
  );
  const roundLoserBracketWinners = completedBracketMatches.filter((m) => m.bracket === "Loser").flatMap((m) =>
    m.winner === "Team A" ? [m.a] : m.winner === "Team B" ? [m.b] : []
  );
  const roundDroppedTeams = completedBracketMatches.filter((m) => m.bracket !== "Loser").flatMap((m) =>
    m.winner === "Team A" ? [m.b] : m.winner === "Team B" ? [m.a] : []
  );
  const winnerTeams = [...waitingWinnerTeams, ...roundWinnerTeams].filter((team) => team.every((p) => players.includes(p)));
  const loserTeams = [...waitingLoserTeams, ...roundLoserBracketWinners, ...roundDroppedTeams].filter((team) => team.every((p) => players.includes(p)));
  const winnerQueue = winnerTeams.flat();
  const loserQueue = loserTeams.flat();
  const grandFinalReady = roundComplete && winnerTeams.length === 1 && loserTeams.length === 1;
  const grandFinalMatch = matches.find((m) => m.bracket === "Final");
  const resetFinalMatch = matches.find((m) => m.bracket === "Reset");
  const resetIsRequired = grandFinalMatch?.status === "Completed" && grandFinalMatch.winner === "Team B";
  const activeResetFinalMatch = resetIsRequired ? resetFinalMatch : undefined;
  const tournamentComplete = activeResetFinalMatch
    ? activeResetFinalMatch.status === "Completed"
    : grandFinalMatch?.status === "Completed" && grandFinalMatch.winner === "Team A";
  const decidingMatch = activeResetFinalMatch ?? grandFinalMatch;
  const championTeam = tournamentComplete
    ? decidingMatch?.winner === "Team A" ? decidingMatch.a : decidingMatch?.b
    : null;
  const canAdvanceQueues = roundComplete && !tournamentComplete &&
    (winnerTeams.length >= 2 || loserTeams.length >= 2 || grandFinalReady);

  const pageTitle: Record<Page, string> = {
    overview: "Overview",
    players: "Player Management",
    matchmaking: "Random Matchmaking",
    games: "Game Management",
    queues: "Winner & Loser Queues",
    history: "Match History",
    display: "Live Court Display",
    subscription: "Subscription",
  };

  function flash(message: string) {
    setNotice(message);
    window.setTimeout(() => setNotice(""), 2800);
  }

  async function handleAuthSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setAuthError("");
    try {
      await apiRequest("login", {
        method: "POST",
        body: JSON.stringify({ email: authEmail, password: authPassword }),
      });
      const data = await apiRequest<{ user: UserRecord; tenants: TenantRecord[] }>("me");
      if (data.user.is_platform_admin) {
        window.location.assign("/admin");
        return;
      }
      setCurrentUser(data.user);
      setTenants(data.tenants);
      setTenantId(data.tenants[0]?.id ?? null);
      setWorkspaceLoading(true);
      setAuthStatus("ready");
      flash("Welcome back.");
    } catch (error) {
      setAuthError(error instanceof Error ? error.message : "Could not sign in.");
    }
  }

  async function logout() {
    try {
      await apiRequest("logout", { method: "POST" });
      setCurrentUser(null);
      setTenants([]);
      setTenantId(null);
      setSessions([]);
      setSessionId(null);
      setPlayers([]);
      setPlayerRecords([]);
      setMatches([]);
      setAuthStatus("signedOut");
    } catch (error) {
      flash(error instanceof Error ? error.message : "Could not sign out.");
    }
  }

  async function addPlayer() {
    const name = newPlayer.trim();
    if (!name) return flash("Enter a player name.");
    if (players.some((p) => p.toLowerCase() === name.toLowerCase())) return flash("This player is already registered.");
    if (tenantId === null || sessionId === null) return flash("Choose an active workspace first.");
    try {
      await apiRequest(`tenants/${tenantId}/sessions/${sessionId}/players`, {
        method: "POST",
        body: JSON.stringify({ name }),
      });
      setNewPlayer("");
      await refreshWorkspace(tenantId, sessionId);
      flash("Player added successfully.");
    } catch (error) {
      flash(error instanceof Error ? error.message : "Could not add player.");
    }
  }

  async function removePlayer(name: string) {
    if (busyPlayers.has(name)) return flash("This player is assigned to an active match.");
    const player = playerRecords.find((record) => record.name === name);
    if (!player || tenantId === null || sessionId === null) return flash("Could not find that player in this session.");
    try {
      await apiRequest(`tenants/${tenantId}/sessions/${sessionId}/players/${player.id}`, { method: "DELETE" });
      await refreshWorkspace(tenantId, sessionId);
      flash("Player removed.");
    } catch (error) {
      flash(error instanceof Error ? error.message : "Could not remove player.");
    }
  }

  async function selectSession(id: number) {
    if (tenantId === null) return;
    setWorkspaceLoading(true);
    setSessionId(id);
    try {
      await refreshWorkspace(tenantId, id);
    } catch (error) {
      flash(error instanceof Error ? error.message : "Could not load that session.");
    } finally {
      setWorkspaceLoading(false);
    }
  }

  async function startNewSession() {
    if (tenantId === null || sessionId === null) return flash("Choose an active workspace first.");
    if (ongoingMatches.length) return flash("End all ongoing matches before starting a new session.");
    setWorkspaceLoading(true);
    try {
      const currentSession = sessions.find((item) => item.id === sessionId);
      let session: SessionRecord;
      let closedSession: SessionRecord | null = null;
      if (currentSession?.status === "active") {
        const result = await apiRequest<{ closed_session: SessionRecord; session: SessionRecord }>(
          `tenants/${tenantId}/sessions/${sessionId}/restart`,
          { method: "POST", body: JSON.stringify({ name: "Open Play" }) },
        );
        closedSession = result.closed_session;
        session = result.session;
      } else {
        session = await apiRequest<SessionRecord>(`tenants/${tenantId}/sessions`, {
          method: "POST",
          body: JSON.stringify({ name: "Open Play", format: sessionFormat, play_type: playType }),
        });
      }
      setSessions((previous) => [
        session,
        ...previous.map((item) => item.id === sessionId
          ? closedSession ?? { ...item, status: "completed" as const }
          : item),
      ]);
      setSessionId(session.id);
      await refreshWorkspace(tenantId, session.id);
      flash("New session started.");
    } catch (error) {
      flash(error instanceof Error ? error.message : "Could not start a new session.");
    } finally {
      setWorkspaceLoading(false);
    }
  }

  async function changeMatchScore(matchId: number, scoringTeam: "Team A" | "Team B", change: 1 | -1) {
    const match = matches.find((item) => item.id === matchId);
    if (!match || match.status !== "Ongoing" || tenantId === null || sessionId === null) return;
    try {
      await apiRequest(`tenants/${tenantId}/sessions/${sessionId}/matches/${matchId}/score`, {
        method: "POST",
        body: JSON.stringify({ team: scoringTeam === "Team A" ? "team_a" : "team_b", change }),
      });
      await refreshWorkspace(tenantId, sessionId);
    } catch (error) {
      flash(error instanceof Error ? error.message : "Could not update the score.");
    }
  }

  async function endMatch(matchId: number) {
    const match = matches.find((item) => item.id === matchId);
    if (!match || match.status !== "Ongoing" || tenantId === null || sessionId === null) return;
    if (match.scoreA === match.scoreB) return flash("The score is tied. Add or correct a point before ending the game.");
    try {
      const result = await apiRequest<{ reset_match: ApiMatchRecord | null }>(
        `tenants/${tenantId}/sessions/${sessionId}/matches/${matchId}/end`,
        { method: "POST" },
      );
      await refreshWorkspace(tenantId, sessionId);
      flash(result.reset_match ? "Grand final reset created." : "Game completed.");
    } catch (error) {
      flash(error instanceof Error ? error.message : "Could not end the game.");
    }
  }

  async function startMatch(matchId: number) {
    if (tenantId === null || sessionId === null) return;
    try {
      await apiRequest(`tenants/${tenantId}/sessions/${sessionId}/matches/${matchId}/start`, { method: "POST" });
      await refreshWorkspace(tenantId, sessionId);
      setLastResultMatchId(null);
    } catch (error) {
      flash(error instanceof Error ? error.message : "Could not start the match.");
    }
  }

  async function updateSessionFormat(format: SessionRecord["format"]) {
    if (tenantId === null || sessionId === null) return flash("Choose an active workspace first.");
    setFormatSaving(true);
    try {
      const session = await apiRequest<SessionRecord>(`tenants/${tenantId}/sessions/${sessionId}`, {
        method: "PATCH",
        body: JSON.stringify({ format }),
      });
      setSessionFormatAvailable(session.format === "tournament" || session.format === "open_play");
      setSessionFormat(session.format === "open_play" ? "open_play" : "tournament");
      flash(format === "tournament" ? "Tournament format selected." : "Open-play format selected.");
    } catch (error) {
      flash(error instanceof Error ? error.message : "Could not update the session format.");
    } finally {
      setFormatSaving(false);
    }
  }

  async function updatePlayType(nextPlayType: PlayType) {
    if (tenantId === null || sessionId === null) return flash("Choose an active workspace first.");
    setFormatSaving(true);
    try {
      const session = await apiRequest<SessionRecord>(`tenants/${tenantId}/sessions/${sessionId}`, {
        method: "PATCH",
        body: JSON.stringify({ play_type: nextPlayType }),
      });
      const available = session.play_type === "singles" || session.play_type === "doubles";
      setPlayTypeAvailable(available);
      setPlayType(session.play_type === "singles" ? "singles" : "doubles");
      flash(nextPlayType === "singles" ? "Singles play selected." : "Doubles play selected.");
    } catch (error) {
      flash(error instanceof Error ? error.message : "Could not update the game type.");
    } finally {
      setFormatSaving(false);
    }
  }

  async function generateMatches() {
    if (round > 0) return flash("The opening round has started. Use the winner and loser queues for later rounds.");
    if (availablePlayers.length < playersPerMatch) return flash(`At least ${playersPerMatch} available players are required for ${playType} play.`);
    if (tenantId === null || sessionId === null) return flash("Choose an active workspace first.");
    try {
      const result = await apiRequest<{ matches: ApiMatchRecord[]; waiting_player_ids: number[] }>(
        `tenants/${tenantId}/sessions/${sessionId}/matches/generate`,
        { method: "POST" },
      );
      await refreshWorkspace(tenantId, sessionId);
      flash(`${result.matches.length} random opening match(es) generated. ${result.waiting_player_ids.length} player(s) waiting.`);
    } catch (error) {
      flash(error instanceof Error ? error.message : "Could not generate matches.");
    }
  }

  async function advanceQueues() {
    if (!currentRoundMatches.length) return flash("Generate the random opening round first.");
    if (!roundComplete) return flash("Complete every match in this round before generating the next bracket round.");
    if (tournamentComplete) return flash("The tournament is complete.");
    if (!canAdvanceQueues) return flash(`Not enough players in either outcome pool to create a ${playType} match.`);
    if (tenantId === null || sessionId === null) return flash("Choose an active workspace first.");
    try {
      const result = await apiRequest<{ bracket: "round" | "final"; matches: ApiMatchRecord[] }>(
        `tenants/${tenantId}/sessions/${sessionId}/matches/advance`,
        { method: "POST" },
      );
      await refreshWorkspace(tenantId, sessionId);
      flash(result.bracket === "final" ? "Grand final created." : `Bracket round created with ${result.matches.length} match(es).`);
    } catch (error) {
      flash(error instanceof Error ? error.message : "Could not advance the bracket.");
    }
  }

  function stat(label: string, value: number, note: string, icon: string) {
    return <div className="stat-card"><div className="stat-top"><span>{label}</span><span className="stat-icon">{icon}</span></div><div className="stat-value">{value}</div><div className="stat-note">{note}</div></div>;
  }

  function matchCard(match: Match) {
    const sideLabel = playType === "singles" ? "PLAYER" : "TEAM";
    return <div className="match-card" key={match.id}>
      <div className="match-top"><span>MATCH {match.displayNumber} · ROUND {match.round}{match.bracket === "Final" ? " · GRAND FINAL" : match.bracket === "Reset" ? " · GRAND FINAL RESET" : match.bracket ? ` · ${match.bracket.toUpperCase()} BRACKET` : " · RANDOM OPENING"}</span><span className={`pill ${match.status.toLowerCase()}`}>{match.status}</span></div>
      <div className="teams">
        <div className="team"><b>{sideLabel} A</b>{match.a.map((p) => <span key={p}>{p}</span>)}</div>
        <div className="versus">VS</div>
        <div className="team"><b>{sideLabel} B</b>{match.b.map((p) => <span key={p}>{p}</span>)}</div>
      </div>
      <div className="match-score">
        <div><span>{sideLabel} A SCORE</span><strong>{match.scoreA}</strong>{match.status === "Ongoing" && <><button className="button button-light button-small" onClick={() => changeMatchScore(match.id, "Team A", -1)} disabled={match.scoreA === 0} aria-label={`Remove point from ${sideLabel.toLowerCase()} A in match ${match.displayNumber}`}>−1</button><button className="button button-light button-small" onClick={() => changeMatchScore(match.id, "Team A", 1)} aria-label={`Add point to ${sideLabel.toLowerCase()} A in match ${match.displayNumber}`}>+1</button></>}</div>
        <b>—</b>
        <div><span>{sideLabel} B SCORE</span><strong>{match.scoreB}</strong>{match.status === "Ongoing" && <><button className="button button-light button-small" onClick={() => changeMatchScore(match.id, "Team B", -1)} disabled={match.scoreB === 0} aria-label={`Remove point from ${sideLabel.toLowerCase()} B in match ${match.displayNumber}`}>−1</button><button className="button button-light button-small" onClick={() => changeMatchScore(match.id, "Team B", 1)} aria-label={`Add point to ${sideLabel.toLowerCase()} B in match ${match.displayNumber}`}>+1</button></>}</div>
      </div>
      {match.status === "Ongoing" && match.startedAt !== undefined && <div className="match-elapsed">ELAPSED · {formatElapsedTime(match.startedAt, now)}</div>}
      {match.status === "Completed" && <div className="winner-note">Winner: <strong>{match.winner === "Team A" ? `${sideLabel} A` : `${sideLabel} B`}</strong> · Final score {match.scoreA}–{match.scoreB}</div>}
      {match.status !== "Completed" && <div className="match-actions">
        {match.status === "Queued" && <button className="button button-light button-small" onClick={() => startMatch(match.id)}>Start match</button>}
        {match.status === "Ongoing" && <><button className="button button-primary button-small" onClick={() => endMatch(match.id)} disabled={match.scoreA === match.scoreB}>End game</button>{match.scoreA === match.scoreB && <span className="score-hint">Scores can’t be tied.</span>}</>}
      </div>}
    </div>;
  }

  function heading(eyebrow: string, title: string, subtitle: string, action?: React.ReactNode) {
    return <div className="page-heading"><div><div className="eyebrow">{eyebrow}</div><h1>{title}</h1><p>{subtitle}</p></div>{action}</div>;
  }

  const selectedTenant = tenants.find((tenant) => tenant.id === tenantId);
  const latestCompletedSession = sessions
    .filter((session) => session.status === "completed" && session.completed_at)
    .reduce<SessionRecord | null>((latest, session) => {
      const sessionCompletedAt = session.completed_at
        ? Date.parse(session.completed_at)
        : Number.NEGATIVE_INFINITY;
      const latestCompletedAt = latest?.completed_at
        ? Date.parse(latest.completed_at)
        : Number.NEGATIVE_INFINITY;
      if (!latest || sessionCompletedAt > latestCompletedAt) {
        return session;
      }
      return latest;
    }, null);
  const content = useMemo(() => {
    if (page === "subscription") return <>
      {heading("ACCOUNT", "Subscription", "Choose or review your club subscription.")}
      {selectedTenant && <SubscriptionPage tenant={selectedTenant} onSubmitted={(plan) => setTenants((previous) => previous.map((tenant) => tenant.id === selectedTenant.id ? {
        ...tenant,
        subscription_plan: plan.name,
        subscription_plan_id: plan.id,
        subscription_amount: plan.price,
        subscription_interval: plan.interval,
        subscription_interval_count: plan.interval_count,
        subscription_status: "pending",
        trial_ends_at: null,
        subscription_ends_at: null,
      } : tenant))} />}
    </>;
    if (page === "overview") return <>
      {heading(`${sessionName.toUpperCase()} · SESSION OVERVIEW`, "Good game starts here.", "Manage players, create matches, and keep every court moving.", <button className="button button-primary" onClick={generateMatches} disabled={!playTypeAvailable || round > 0 || availablePlayers.length < playersPerMatch}>＋ {round > 0 ? "Opening round generated" : "Generate matches"}</button>)}
      <div className="stats-grid">
        {stat("REGISTERED PLAYERS", players.length, "Players in this session", "♙")}
        {stat("ACTIVE MATCHES", ongoingMatches.length, "Currently on court", "▣")}
        {stat("QUEUED MATCHES", queuedMatches.length, "Waiting to play", "◷")}
        {stat("COMPLETED GAMES", completedMatches.length, "Results recorded", "✓")}
      </div>
      <div className="dashboard-columns">
        <section className="panel"><div className="panel-heading"><h3>Match activity</h3><span>Current session</span></div>
          {activeMatches.length ? activeMatches.slice(0, 3).map(matchCard) : <Empty>No active matches yet. Generate your first round to get started.</Empty>}
          <button className="button button-light button-small" onClick={() => setPage("games")}>View all matches →</button>
        </section>
        <section className="panel"><div className="panel-heading"><h3>Session snapshot</h3><span>Live</span></div>
          <InfoRow icon="♙" title={`${players.length} players registered`} detail="Ready for session play" />
          <InfoRow icon="▣" title={`${ongoingMatches.length} matches on court`} detail="Currently in progress" />
          <InfoRow icon="⇄" title={`${availablePlayers.length} available players`} detail="Not assigned to active matches" />
          <InfoRow icon="✓" title={`${completedMatches.length} results recorded`} detail="In this session" />
        </section>
      </div>
      <section className="panel quick-panel"><div className="panel-heading"><h3>Quick actions</h3><span>Session tools</span></div><div className="quick-actions">
        <button className="button button-light" onClick={() => setPage("players")}>＋ Add players</button>
        <button className="button button-light" onClick={() => setPage("matchmaking")}>⤨ Create matchups</button>
        <button className="button button-light" onClick={() => setPage("queues")}>⇄ Manage queues</button>
        <button className="button button-light" onClick={() => setPage("display")}>▣ Open live display</button>
      </div></section>
    </>;

    if (page === "players") return <>
      {heading("SESSION SETUP", "Player management", "Register and organize the players participating in your current session.")}
      <section className="panel"><div className="panel-heading"><h3>Add a player</h3><span>{players.length} registered</span></div>
        <div className="add-player-form"><div className="field"><label htmlFor="player-name">PLAYER NAME</label><input id="player-name" value={newPlayer} onChange={(e) => setNewPlayer(e.target.value)} onKeyDown={(e) => e.key === "Enter" && addPlayer()} placeholder="Enter full name" /></div><div className="field"><label>SESSION</label><input value={sessionName} disabled /></div><button className="button button-primary" onClick={addPlayer}>＋ Add player</button></div>
      </section>
      <section className="panel section-gap"><div className="panel-heading"><h3>Registered players</h3><input className="search-input" value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Search players..." /></div>
        <div className="table-wrap"><table><thead><tr><th>PLAYER</th><th>SESSION STATUS</th><th>GAMES PLAYED</th><th>ACTION</th></tr></thead><tbody>
          {players.filter((p) => p.toLowerCase().includes(search.toLowerCase())).map((p) => <tr key={p}><td><strong>{p}</strong></td><td><span className={`pill ${busyPlayers.has(p) ? "ongoing" : "completed"}`}>{busyPlayers.has(p) ? "Assigned" : "Available"}</span></td><td>{completedMatches.filter((m) => [...m.a, ...m.b].includes(p)).length}</td><td><button className="text-button" disabled={busyPlayers.has(p)} onClick={() => removePlayer(p)}>Remove</button></td></tr>)}
        </tbody></table></div>
      </section>
    </>;

    if (page === "matchmaking") return <>
      {heading("MATCH GENERATION", `${sessionFormat === "tournament" ? "Tournament" : "Open-play"} ${playType} matchups`, sessionFormat === "tournament"
        ? `Start with randomized ${playType} matchups, then continue through the winner and loser brackets.`
        : `Start with random ${playType} matchups, then play through winner and loser brackets to crown a champion.`)}
      {!sessionFormatAvailable && <div className="notice">The API has not returned a session format. Run <code>php artisan migrate --force</code> in the Railway backend, then reload. This session is shown as Tournament until its format is available.</div>}
      {!playTypeAvailable && <div className="notice">The API has not returned a game type. Run <code>php artisan migrate --force</code> in the Railway backend, then reload. This session is shown as Doubles until its format is available.</div>}
      <div className="notice">{sessionFormat === "tournament"
        ? `The opening round randomly assigns available players to ${playType} matches. Winners advance in the winner bracket; losers drop to the loser bracket. Loser-bracket losses are eliminated. ${playType === "doubles" ? "Partners stay together, and unpaired teams receive byes." : "Unpaired players receive byes."}`
        : playType === "doubles"
          ? "Open play starts with random doubles teams. Match results keep each player in the winner or loser bracket, and partners are randomly reassigned each round when possible. Prior partners are avoided when another pairing is available. The bracket champions meet in the grand final, with a reset final if the loser-bracket side wins."
          : "Open play starts with random singles matchups. Each player stays in the winner or loser bracket based on their result; a second loss in the loser bracket eliminates them. The bracket champions meet in the grand final, with a reset final if the loser-bracket player wins."}</div>
      <div className="dashboard-columns">
        <section className="panel">
          <div className="panel-heading"><h3>Match generation setup</h3><span>{round > 0 ? `ROUND ${round} · ${roundComplete ? "COMPLETE" : "IN PROGRESS"}` : "ROUND 1"}</span></div>
          <div className="large-number">{availablePlayers.length}</div>
          <p className="muted">Players available for new matches</p>
          <div className="field section-gap">
            <label htmlFor="session-format">SESSION FORMAT</label>
            <select id="session-format" value={sessionFormat} disabled={!sessionFormatAvailable || round > 0 || formatSaving} onChange={(event) => { const format = event.target.value; if (format === "tournament" || format === "open_play") void updateSessionFormat(format); }}>
              <option value="tournament">Tournament · winner/loser brackets</option>
              <option value="open_play">Random open play · winner/loser brackets</option>
            </select>
          </div>
          <div className="field section-gap">
            <label htmlFor="play-type">GAME TYPE</label>
            <select id="play-type" value={playType} disabled={!playTypeAvailable || round > 0 || formatSaving} onChange={(event) => { const type = event.target.value; if (type === "singles" || type === "doubles") void updatePlayType(type); }}>
              <option value="doubles">Doubles · 2 vs 2</option>
              <option value="singles">Singles · 1 vs 1</option>
            </select>
          </div>
          {round > 0 && <p className="muted">Session format and game type are locked after match generation. Start a new session to change them.</p>}
          <div className="setting-row"><span>Assignment method</span><strong>{round ? sessionFormat === "open_play" && playType === "doubles" ? "Brackets · rotating partners" : "Winner / loser bracket" : "Random opening draw"}</strong></div>
          <button className="button button-primary full-button" onClick={generateMatches} disabled={!sessionFormatAvailable || !playTypeAvailable || formatSaving || round > 0 || availablePlayers.length < playersPerMatch}>⤨ {round > 0 ? "Opening round generated" : `Generate random ${playType} round`}</button>
        </section>
        <section className="panel">
          <div className="panel-heading"><h3>Opening draw summary</h3></div>
          <InfoRow icon="♙" title={`${availablePlayers.length} available players`} detail="Eligible for the opening draw" />
          <InfoRow icon="▤" title={`${Math.floor(availablePlayers.length / playersPerMatch)} possible matches`} detail={`Based on groups of ${playersPerMatch}`} />
          <InfoRow icon="◷" title={`${availablePlayers.length % playersPerMatch} waiting players`} detail={`Not enough players for another ${playType} match`} />
        </section>
      </div>
      <section className="panel section-gap"><div className="panel-heading"><h3>Current matchups</h3><span>{activeMatches.length} active</span></div>{activeMatches.length ? activeMatches.map(matchCard) : <Empty>No matchups generated yet.</Empty>}</section>
    </>;

    if (page === "games") return <>
      {heading("COURT OPERATIONS", "Game management", `Monitor ${playType} match status and record match outcomes.`)}
      <div className="notice">Use +1 to add a point or −1 to correct a scoring mistake. Games do not end automatically; select End game when play is finished. A winner must have a higher score. There is no game timer.</div>
      <div className="stats-grid">{stat("ONGOING", ongoingMatches.length, "Currently playing", "▣")}{stat("QUEUED", queuedMatches.length, "Waiting to start", "◷")}{stat("COMPLETED", completedMatches.length, "Finished matches", "✓")}{stat("AVAILABLE PLAYERS", availablePlayers.length, "Not assigned", "♙")}</div>
      <section className="panel"><div className="panel-heading"><h3>Match board</h3><span>{matches.length} total matches</span></div>{matches.length ? matches.map(matchCard) : <Empty>No games yet. Generate matches to populate the board.</Empty>}</section>
    </>;

    if (page === "queues") return <>
      {heading(sessionFormat === "open_play" && playType === "doubles" ? "RANDOM PARTNER ROTATION" : "DOUBLE-ELIMINATION BRACKET", "Winner & loser queues", sessionFormat === "open_play" && playType === "doubles" ? "Players stay in their outcome bracket while partners are redrawn each round." : `Track ${bracketEntryLabel} from the random opening draw through the championship final.`)}
      {tournamentComplete && championTeam && <div className="notice"><strong>Champion crowned!</strong> {championTeam.join(" and ")} {championTeam.length === 1 ? "wins" : "win"} {sessionFormat === "open_play" ? "open play" : "the tournament"}.</div>}
      {activeResetFinalMatch && !tournamentComplete && <div className="notice">The loser-bracket side won the grand final. Play the reset final to decide the champion.</div>}
      <div className="notice">{sessionFormat === "open_play"
        ? playType === "doubles"
          ? "Each player's match result determines their bracket. Partners are randomly reassigned within that bracket for the next round, with previous partners avoided when another pairing is possible. Loser-bracket players are eliminated after a second loss; bracket champions meet in the grand final, with a reset final if the loser-bracket pair wins."
          : "Each singles result determines the player's bracket. Winner-bracket losers drop to the loser bracket; a second loser-bracket loss eliminates the player. The bracket finalists meet in the grand final, with a reset final if the loser-bracket player wins."
        : playType === "doubles"
          ? "After the random opening round, winner-bracket teams that lose drop into the loser bracket. Loser-bracket teams that lose are eliminated. Winners advance within their bracket, and unpaired teams receive byes. The two bracket champions meet in the grand final; if the loser-bracket champion wins, a reset final is played."
          : "Players who win advance in the winner bracket; players who lose drop to the loser bracket. A second loss eliminates a player. Unpaired players receive byes, and the two bracket finalists meet in the grand final; if the loser-bracket player wins, a reset final is played."}</div>
      <div className="notice">Winner and loser brackets stay separate. If a bracket has an odd number of {playType === "singles" ? "players" : "teams"}, its unmatched {playType === "singles" ? "player" : "team"} gets a bye: no match or win/loss is recorded, and they wait in that same bracket for a pairing.</div>
      <div className="dashboard-columns">
        <section className="panel"><div className="panel-heading"><h3>🏆 Winner queue</h3><span>{winnerQueue.length} players · {winnerTeams.length} {playType === "singles" ? "entries" : "teams"}</span></div>{winnerTeams.length ? winnerTeams.flatMap((team, teamIndex) => team.map((p, playerIndex) => <InfoRow key={`${teamIndex}-${p}`} icon={playerIndex ? "↳" : String(teamIndex + 1)} title={p} detail={waitingWinnerTeams.includes(team) ? "Bye · no match result; waiting in this bracket" : `Winner · round ${round}`} />)) : <Empty>{`Winning ${bracketEntryLabel} appear here after round results are recorded.`}</Empty>}</section>
        <section className="panel"><div className="panel-heading"><h3>↻ Loser queue</h3><span>{loserQueue.length} players · {loserTeams.length} {playType === "singles" ? "entries" : "teams"}</span></div>{loserTeams.length ? loserTeams.flatMap((team, teamIndex) => team.map((p, playerIndex) => <InfoRow key={`${teamIndex}-${p}`} icon={playerIndex ? "↳" : String(teamIndex + 1)} title={p} detail={waitingLoserTeams.includes(team) ? "Bye · no match result; waiting in this bracket" : `Loser · round ${round}`} />)) : <Empty>Losing players appear here after match results are recorded.</Empty>}</section>
      </div>
      <section className="panel section-gap"><div className="panel-heading"><h3>{grandFinalReady ? "Grand final" : activeResetFinalMatch && !tournamentComplete ? "Grand final reset" : tournamentComplete ? "Champion crowned" : "Next bracket round"}</h3><span>{tournamentComplete ? "Champion decided" : roundComplete ? "Current round complete" : "Waiting for results"}</span></div><p className="muted">{grandFinalReady ? `The winner-bracket ${playType === "singles" ? "player" : "team"} plays the loser-bracket ${playType === "singles" ? "player" : "team"}. If the loser-bracket side wins, a reset final will decide the champion.` : activeResetFinalMatch && !tournamentComplete ? "Play the reset final. Its winner is the champion." : tournamentComplete ? "The final has been completed." : sessionFormat === "open_play" && playType === "doubles" ? "Players advance based on their match result and are randomly paired with new partners in their bracket when possible." : playType === "singles" ? "Players advance based on match results; unpaired players receive byes." : "Winner-bracket winners advance; their opponents drop to the loser bracket. In the loser bracket, winners advance and losers are eliminated. Teams keep their partners, and unpaired teams receive byes."}</p><button className="button button-primary" onClick={advanceQueues} disabled={!canAdvanceQueues}>{grandFinalReady ? "Create grand final →" : "Generate next bracket round →"}</button>{roundComplete && !canAdvanceQueues && !tournamentComplete && !activeResetFinalMatch && <p className="muted">No further matches can be formed from these queues.</p>}</section>
    </>;

    if (page === "history") return <>
      {heading("SESSION RECORDS", "Match history", "Review completed matches and their recorded outcomes.")}
      <section className="panel"><div className="panel-heading"><h3>Completed matches</h3><span>{completedMatches.length} records</span></div>
        {completedMatches.length ? <div className="table-wrap"><table><thead><tr><th>MATCH</th><th>ROUND</th><th>BRACKET</th><th>{playType === "singles" ? "PLAYER A" : "TEAM A"}</th><th>{playType === "singles" ? "PLAYER B" : "TEAM B"}</th><th>FINAL SCORE</th><th>WINNER</th><th>ELAPSED</th><th>FINISHED</th></tr></thead><tbody>{completedMatches.map((m) => <tr key={m.id}><td>#{m.displayNumber}</td><td>{m.round}</td><td>{m.bracket ?? "Opening"}</td><td>{m.a.join(" + ")}</td><td>{m.b.join(" + ")}</td><td>{m.scoreA}–{m.scoreB}</td><td><span className="pill completed">{m.winner === "Team A" ? `${sideLabel} A` : `${sideLabel} B`}</span></td><td>{formatDuration(m.durationSeconds)}</td><td>{formatFinishedAt(m.completedAt)}</td></tr>)}</tbody></table></div> : <Empty>No completed matches to display yet.</Empty>}
      </section>
    </>;

    return <>{heading("PUBLIC DISPLAY", "Live court display", "A presentation-ready view for a TV, monitor, or public screen.", <button className="button button-primary" onClick={() => document.getElementById("live-board")?.requestFullscreen?.()}>⛶ Fullscreen</button>)}
      <section className="live-board" id="live-board">
        <div className="live-header"><div><div className="live-eyebrow">LIVE SESSION</div><h2>COURT FLOW <span>●</span></h2><p>{sessionName} · {playType === "singles" ? "Singles" : "Doubles"} · {sessionFormat === "tournament" ? "Tournament" : "Open Play"}</p></div><span className="live-badge">● LIVE</span></div>
        <div className="live-columns">
          <div className="live-box"><h3>NOW PLAYING</h3>{ongoingMatches.length ? ongoingMatches.map((m) => <div className="live-match" key={m.id}><small>MATCH {m.displayNumber} · ROUND {m.round}</small><strong>{m.a.join(" + ")}</strong><span>VS</span><strong>{m.b.join(" + ")}</strong><strong className="live-score">{m.scoreA} — {m.scoreB}</strong>{m.startedAt !== undefined && <strong className="live-elapsed">PLAYING FOR · {formatElapsedTime(m.startedAt, now)}</strong>}</div>) : <p className="live-empty">No ongoing matches. Check back shortly.</p>}</div>
          <div className="live-box"><h3>UP NEXT</h3>{queuedMatches.length ? queuedMatches.map((m) => <div className="live-match" key={m.id}><small>MATCH {m.displayNumber} · ROUND {m.round}</small><strong>{m.a.join(" + ")}</strong><span>VS</span><strong>{m.b.join(" + ")}</strong><strong className="live-score">0 — 0</strong></div>) : <p className="live-empty">No upcoming matches in queue.</p>}</div>
        </div>
        {lastResultMatch && <div className="live-result">
          <div className="live-result-heading">LAST RESULT · MATCH {lastResultMatch.displayNumber}</div>
          <div className="live-result-teams">
            <div className={lastResultMatch.winner === "Team A" ? "live-result-winner" : ""}>
              <strong>{lastResultMatch.a.join(" + ")}</strong>
        <span>{sideLabel} A · {lastResultMatch.scoreA}</span>
            </div>
            <b>—</b>
            <div className={lastResultMatch.winner === "Team B" ? "live-result-winner" : ""}>
              <strong>{lastResultMatch.b.join(" + ")}</strong>
        <span>{sideLabel} B · {lastResultMatch.scoreB}</span>
            </div>
          </div>
          <p>Winner: <strong>{lastResultMatch.winner === "Team A" ? lastResultMatch.a.join(" + ") : lastResultMatch.b.join(" + ")}</strong></p>
        </div>}
        <div className="live-footer"><span>PLAY FAIR. PLAY MORE.</span><span>{players.length} REGISTERED PLAYERS · {completedMatches.length} MATCHES COMPLETED</span></div>
      </section>
      <section className="panel section-gap"><div className="panel-heading"><h3>Public court display</h3><span>Shareable read-only view</span></div><p className="muted">Open the live display on a TV or share it with spectators. It refreshes automatically from the server.</p>{publicToken && <a className="button button-light button-small display-link" href={`/display/${publicToken}`} target="_blank" rel="noreferrer">Open public display ↗</a>}</section>
    </>;
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [page, players, matches, round, newPlayer, search, notice, now, sessionName, sessionFormat, playType, playTypeAvailable, playersPerMatch, sideLabel, bracketEntryLabel, formatSaving, publicToken, tenantId, sessionId, tenants]);

  if (authStatus === "checking" || (authStatus === "ready" && workspaceLoading)) {
    return <main className="auth-page"><section className="auth-card"><div className="brand-mark">P</div><h1>Loading Court Flow</h1><p className="muted">Connecting to your workspace…</p></section></main>;
  }

  if (authStatus !== "ready") {
    return <main className="auth-page"><section className="auth-card">
      <div className="brand-mark">P</div>
      <div className="eyebrow">COURT FLOW · PICKLEBALL MANAGEMENT</div>
      <h1>Welcome back</h1>
      <p className="muted">Sign in with the account provided by your club administrator.</p>
      {authError && <div className="notice auth-error">{authError}</div>}
      <form className="auth-form" onSubmit={handleAuthSubmit}>
        <div className="field"><label htmlFor="auth-email">EMAIL</label><input id="auth-email" type="email" autoComplete="email" required value={authEmail} onChange={(event) => setAuthEmail(event.target.value)} /></div>
        <div className="field"><label htmlFor="auth-password">PASSWORD</label><input id="auth-password" type="password" autoComplete="current-password" required value={authPassword} onChange={(event) => setAuthPassword(event.target.value)} /></div>
        <button className="button button-primary full-button" type="submit">Sign in</button>
      </form>
    </section></main>;
  }

  if (selectedTenant && ["expired", "suspended", "pending"].includes(selectedTenant.subscription_status)) {
    return <main className="auth-page"><section className="auth-card">
      <SubscriptionPage tenant={selectedTenant} onSubmitted={(plan) => setTenants((previous) => previous.map((tenant) => tenant.id === selectedTenant.id ? {
        ...tenant,
        subscription_plan: plan.name,
        subscription_plan_id: plan.id,
        subscription_amount: plan.price,
        subscription_interval: plan.interval,
        subscription_interval_count: plan.interval_count,
        subscription_status: "pending",
        trial_ends_at: null,
        subscription_ends_at: null,
      } : tenant))} />
      <button className="button button-light full-button" onClick={logout}>Sign out</button>
    </section></main>;
  }

  return <div className="app-shell">
    <aside className="sidebar">
      <div className="brand"><div className="brand-mark">P</div><div><strong>COURT FLOW</strong><small>PICKLEBALL MANAGEMENT</small></div></div>
      <div className="sidebar-nav">
        <div className="nav-label">WORKSPACE</div>
        {navItems.filter((item) => item.group === "WORKSPACE").map((item) => <button key={item.id} className={`nav-item ${page === item.id ? "selected" : ""}`} onClick={() => setPage(item.id)}><span>{item.icon}</span>{item.label}</button>)}
        <div className="nav-label display-label">DISPLAY</div>
        {navItems.filter((item) => item.group === "DISPLAY").map((item) => <button key={item.id} className={`nav-item ${page === item.id ? "selected" : ""}`} onClick={() => setPage(item.id)}><span>{item.icon}</span>{item.label}</button>)}
      </div>
      <div className="sidebar-session"><b>● {sessions.find((session) => session.id === sessionId)?.status === "completed" ? "SESSION CLOSED" : "SESSION ACTIVE"}</b><span>{sessionName}</span><small>{tenants.find((tenant) => tenant.id === tenantId)?.name}</small>
        <button className="button button-light button-small session-new-button" onClick={startNewSession}>{sessions.find((session) => session.id === sessionId)?.status === "completed" ? "＋ Start new session" : "＋ End & start new session"}</button>
      </div>
    </aside>
    <main className="main-area">
      <header className="topbar"><div className="breadcrumb">{tenants.find((tenant) => tenant.id === tenantId)?.name ?? "Workspace"} <span>/</span> <strong>{pageTitle[page]}</strong></div><div className="admin">
        {tenants.length > 1 && <select className="workspace-select" aria-label="Select workspace" value={tenantId ?? ""} onChange={(event) => { setWorkspaceLoading(true); setSessionId(null); setPlayers([]); setPlayerRecords([]); setMatches([]); setTenantId(Number(event.target.value)); }}>
          {tenants.map((tenant) => <option key={tenant.id} value={tenant.id}>{tenant.name}</option>)}
        </select>}
        {sessions.length > 1 && <select className="workspace-select" aria-label="Select session" value={sessionId ?? ""} onChange={(event) => { void selectSession(Number(event.target.value)); }}>
          {sessions.map((session) => <option key={session.id} value={session.id}>
            {session.name} · {session.status === "active"
              ? "Active"
              : `${session.id === latestCompletedSession?.id ? "Latest completed" : "Completed"} · ${formatSessionCompletion(session.completed_at)}`}
          </option>)}
        </select>}
        <div className="avatar">{currentUser?.name.slice(0, 1).toUpperCase() ?? "U"}</div><b>{currentUser?.name ?? "Organizer"}</b><button className="text-button" onClick={logout}>Sign out</button>
      </div></header>
      <div className="content-area">{content}</div>
      <footer className="footer">COURT FLOW <span>·</span> PICKLEBALL MANAGEMENT</footer>
    </main>
    {notice && <div className="toast">{notice}</div>}
  </div>;
}

function InfoRow({ icon, title, detail }: { icon: string; title: string; detail: string }) {
  return <div className="info-row"><div className="info-icon">{icon}</div><div><strong>{title}</strong><small>{detail}</small></div></div>;
}

function SubscriptionPage({ tenant, onSubmitted }: { tenant: TenantRecord; onSubmitted: (plan: SubscriptionPlanRecord) => void }) {
  const [plans, setPlans] = useState<SubscriptionPlanRecord[]>([]);
  const [selectedPlanId, setSelectedPlanId] = useState<number | null>(null);
  const [loading, setLoading] = useState(true);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState("");
  const [message, setMessage] = useState("");

  useEffect(() => {
    let active = true;
    apiRequest<SubscriptionPlanRecord[]>("subscription-plans")
      .then((result) => { if (active) setPlans(result); })
      .catch((requestError) => { if (active) setError(requestError instanceof Error ? requestError.message : "Could not load subscription plans."); })
      .finally(() => { if (active) setLoading(false); });
    return () => { active = false; };
  }, []);

  async function submitRequest(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    const plan = plans.find((item) => item.id === selectedPlanId);
    if (!plan) return setError("Choose an available plan first.");
    setSubmitting(true);
    setError("");
    setMessage("");
    try {
      const result = await apiRequest<{ message: string }>(`tenants/${tenant.id}/subscription-request`, {
        method: "POST",
        body: JSON.stringify({ plan_id: plan.id }),
      });
      setMessage(result.message);
      onSubmitted(plan);
    } catch (requestError) {
      setError(requestError instanceof Error ? requestError.message : "Could not submit the subscription request.");
    } finally {
      setSubmitting(false);
    }
  }

  const formatInterval = (plan: SubscriptionPlanRecord) => {
    if (plan.interval === "custom") return `Every ${plan.interval_count} day${plan.interval_count === 1 ? "" : "s"}`;
    const unit = { daily: "day", weekly: "week", monthly: "month", yearly: "year" }[plan.interval];
    return plan.interval_count === 1 ? `Per ${unit}` : `Every ${plan.interval_count} ${unit}s`;
  };
  const formatDate = (value: string | null) => value ? new Date(value).toLocaleDateString() : "—";

  return <section className="subscription-page">
    <div className="subscription-summary">
      <div className="subscription-summary-heading"><span className="eyebrow">{tenant.name}</span><span className={`subscription-status ${tenant.subscription_status}`}>{tenant.subscription_status === "pending" ? "Payment pending" : tenant.subscription_status}</span></div>
      {tenant.subscription_status === "trial" ? <><h2>Your 7-day free trial is active</h2><p>Choose a plan below when you are ready to subscribe. Your trial ends {formatDate(tenant.trial_ends_at)}.</p></> :
        tenant.subscription_status === "active" ? <><h2>{tenant.subscription_plan} subscription</h2><p>{tenant.subscription_amount ? `₱${Number(tenant.subscription_amount).toLocaleString("en-PH", { minimumFractionDigits: 2 })}` : "Paid plan"} · Access through {formatDate(tenant.subscription_ends_at)}.</p><p className="subscription-access-note">To avoid interrupting your current subscription, contact the platform administrator before its end date to arrange renewal.</p></> :
          tenant.subscription_status === "pending" ? <><h2>Waiting for payment confirmation</h2><p>Your workspace access is paused while this request is pending. Contact the Court Flow administrator to arrange manual payment and confirm your subscription.</p></> :
            <><h2>{tenant.subscription_status === "expired" ? "Your subscription has ended" : "Workspace access is paused"}</h2><p>Select a plan and send a request. Contact the Court Flow administrator to arrange manual payment; access is restored after confirmation.</p></>}
    </div>
    {error && <div className="notice auth-error" role="alert">{error}</div>}
    {message && <div className="admin-success" role="status">{message}</div>}
    {tenant.subscription_status === "active" ? <div className="panel"><p className="muted">Your subscription is active. Contact the platform administrator before the period ends to arrange renewal.</p></div> : loading ? <div className="panel"><p className="muted">Loading plans…</p></div> : plans.length === 0 ? <div className="panel"><p className="muted">No subscription plans are currently available. Contact your platform administrator.</p></div> :
      <form className="subscription-request-form" onSubmit={(event) => void submitRequest(event)}>
        <div className="subscription-plan-grid">{plans.map((plan) => <label key={plan.id} className={`subscription-plan-option ${selectedPlanId === plan.id ? "selected" : ""}`}>
          <input type="radio" name="subscription-plan" value={plan.id} checked={selectedPlanId === plan.id} onChange={() => { setSelectedPlanId(plan.id); setError(""); }} />
          <span className="subscription-plan-option-name">{plan.name}</span>
          <strong>₱{Number(plan.price).toLocaleString("en-PH", { minimumFractionDigits: 2 })}</strong>
          <small>{formatInterval(plan)}</small>
        </label>)}</div>
        <div className="subscription-request-footer"><p>Payment is handled manually. Sending a request pauses workspace access until an administrator confirms payment.</p><button className="button button-primary" type="submit" disabled={submitting || selectedPlanId === null}>{submitting ? "Sending request…" : tenant.subscription_status === "pending" ? "Request a different plan" : "Request subscription"}</button></div>
      </form>}
  </section>;
}

function Empty({ children }: { children: React.ReactNode }) {
  return <div className="empty-state">{children}</div>;
}
