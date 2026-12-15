 "use client";

 import { FormEvent, Fragment, useCallback, useEffect, useMemo, useState } from "react";
 import { ApiError, apiRequest } from "./lib/api";

type Status = "Queued" | "Ready" | "Ongoing" | "Completed" | "Cancelled";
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
  bracket?: "Winner" | "Loser" | "Final" | "Reset" | "Group" | "Third place";
  courtId?: number;
  courtName?: string;
  scheduledAt?: string;
  estimatedDurationMinutes?: number;
  completionType?: "normal" | "forfeit" | "walkover" | "corrected";
  resultNote?: string | null;
  gamesWonA: number;
  gamesWonB: number;
  gamesCount: number;
  gameScores: string[];
};
type PlayerRecord = { id: number; name: string; checked_in?: boolean };
type SessionTeamRecord = { id: number; name: string; team_number: number; players: PlayerRecord[] };
type CourtRecord = { id: number; name: string; is_available: boolean; active_matches_count?: number };
type AuditEvent = { id: number; action: string; entity_type: string | null; entity_id: number | null; details: Record<string, unknown>; created_at: string; user_name: string | null };
type StandingsRecord = {
  rank: number;
  competitor_id: string;
  name: string;
  matches_played: number;
  wins: number;
  losses: number;
  points_for: number;
  points_against: number;
  point_differential: number;
  win_percentage: number;
  head_to_head_wins: Record<string, number>;
  head_to_head_score: number;
  byes: number;
  tournament_points: number;
  buchholz_score: number;
  player_names: string[];
  group?: string | null;
  group_rank?: number;
};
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
  tournament_format?: "single_elimination" | "double_elimination" | "round_robin" | "swiss" | "group_knockout";
  team_assignment_mode?: "random" | "manual";
  tournament_settings?: { round_robin_type?: "full" | "mini" | "double"; matches_per_competitor?: number; number_of_rounds?: number; initial_pairing?: "random" | "seeded"; swiss_tiebreaker?: "buchholz" | "point_differential"; number_of_groups?: number; qualifiers_per_group?: number; group_round_robin_type?: "full" | "mini"; group_matches_per_competitor?: number; group_assignment_mode?: "random" | "manual"; manual_group_assignments?: Record<string, string>; points_per_game?: number | null; win_by_two?: boolean; best_of?: 1 | 3 | 5; playoff_qualifiers?: number; third_place_match?: boolean };
  teams_locked_at?: string | null;
  public_token: string;
  completed_at: string | null;
};
type UserRecord = { id: number; name: string; email: string; is_platform_admin: boolean };
type ApiMatchRecord = {
  id: number;
  round: number;
  team_a: number[];
  team_b: number[];
  status: "queued" | "ongoing" | "completed" | "cancelled";
  completion_type?: "normal" | "forfeit" | "walkover" | "corrected";
  result_note?: string | null;
  score_a: number;
  score_b: number;
  started_at: string | null;
  completed_at: string | null;
  can_correct_results?: boolean;
  duration_seconds: number | null;
  winner: "team_a" | "team_b" | null;
  bracket: "winner" | "loser" | "final" | "reset" | "group" | "third_place" | null;
  court_id?: number | null;
  court?: { id: number; name: string } | null;
  scheduled_at?: string | null;
  estimated_duration_minutes?: number;
  games?: { game_number: number; score_a: number; score_b: number; winner: "team_a" | "team_b" }[];
};
type Page = "overview" | "players" | "matchmaking" | "games" | "courts" | "queues" | "standings" | "reports" | "audit" | "history" | "display" | "subscription";

const navItems: { id: Page; label: string; icon: string; group: string }[] = [
  { id: "overview", label: "Overview", icon: "▦", group: "WORKSPACE" },
  { id: "players", label: "Players", icon: "♙", group: "WORKSPACE" },
  { id: "matchmaking", label: "Matchmaking", icon: "⤨", group: "WORKSPACE" },
  { id: "games", label: "Game Management", icon: "▤", group: "WORKSPACE" },
  { id: "courts", label: "Courts & schedule", icon: "▣", group: "WORKSPACE" },
  { id: "queues", label: "Winner & Loser Queues", icon: "⇄", group: "WORKSPACE" },
  { id: "standings", label: "Standings", icon: "♜", group: "WORKSPACE" },
  { id: "reports", label: "Reports & exports", icon: "▧", group: "WORKSPACE" },
  { id: "audit", label: "Organizer activity", icon: "◷", group: "WORKSPACE" },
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

function localDateTimeValue(value?: string) {
  if (!value) return "";
  const date = new Date(value);
  const offset = date.getTimezoneOffset() * 60_000;
  return new Date(date.getTime() - offset).toISOString().slice(0, 16);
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
  const [canCorrectResults, setCanCorrectResults] = useState(false);
  const [correctingMatchId, setCorrectingMatchId] = useState<number | null>(null);
  const [correctedScoreA, setCorrectedScoreA] = useState(0);
  const [correctedScoreB, setCorrectedScoreB] = useState(0);
  const [correctionNote, setCorrectionNote] = useState("");
  const [tournamentFormat, setTournamentFormat] = useState<NonNullable<SessionRecord["tournament_format"]>>("double_elimination");
  const [roundRobinType, setRoundRobinType] = useState<"full" | "mini" | "double">("full");
  const [matchesPerCompetitor, setMatchesPerCompetitor] = useState(3);
  const [numberOfRounds, setNumberOfRounds] = useState(5);
  const [initialPairing, setInitialPairing] = useState<"random" | "seeded">("random");
  const [swissTiebreaker, setSwissTiebreaker] = useState<"buchholz" | "point_differential">("buchholz");
  const [numberOfGroups, setNumberOfGroups] = useState(2);
  const [qualifiersPerGroup, setQualifiersPerGroup] = useState(2);
  const [groupSchedule, setGroupSchedule] = useState<"full" | "mini">("full");
  const [groupMatchesPerCompetitor, setGroupMatchesPerCompetitor] = useState(3);
  const [groupAllocationMode, setGroupAllocationMode] = useState<"random" | "manual">("random");
  const [manualGroupAssignments, setManualGroupAssignments] = useState<Record<string, string>>({});
  const [pointsPerGame, setPointsPerGame] = useState(0);
  const [bestOf, setBestOf] = useState<1 | 3 | 5>(1);
  const [playoffQualifiers, setPlayoffQualifiers] = useState(0);
  const [thirdPlaceMatch, setThirdPlaceMatch] = useState(false);
  const [bracketStage, setBracketStage] = useState<string | null>(null);
  const [winByTwo, setWinByTwo] = useState(false);
  const [teamAssignmentMode, setTeamAssignmentMode] = useState<"random" | "manual">("random");
  const [sessionTeams, setSessionTeams] = useState<SessionTeamRecord[]>([]);
  const [standings, setStandings] = useState<StandingsRecord[]>([]);
  const [reportType, setReportType] = useState<"summary" | "registration" | "attendance" | "teams" | "matches" | "brackets" | "standings" | "player_statistics" | "team_statistics" | "court_utilization" | "champions">("summary");
  const [reportRows, setReportRows] = useState<Record<string, string | number | null>[]>([]);
  const [reportBusy, setReportBusy] = useState(false);
  const [auditEvents, setAuditEvents] = useState<AuditEvent[]>([]);
  const [courts, setCourts] = useState<CourtRecord[]>([]);
  const [newCourtName, setNewCourtName] = useState("");
  const [teamsLockedAt, setTeamsLockedAt] = useState<string | null>(null);
  const [manualPlayerA, setManualPlayerA] = useState<number | "">("");
  const [manualPlayerB, setManualPlayerB] = useState<number | "">("");
  const [teamBusy, setTeamBusy] = useState(false);
  const [editingTeamId, setEditingTeamId] = useState<number | null>(null);
  const [editingPlayerA, setEditingPlayerA] = useState<number | "">("");
  const [editingPlayerB, setEditingPlayerB] = useState<number | "">("");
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
  const [manualMatchA, setManualMatchA] = useState<(number | "")[]>([]);
  const [manualMatchB, setManualMatchB] = useState<(number | "")[]>([]);
  const [search, setSearch] = useState("");
  const [notice, setNotice] = useState("");
  const [lastResultMatchId, setLastResultMatchId] = useState<number | null>(null);
  const [now, setNow] = useState(() => Date.now());

  const refreshWorkspace = useCallback(async (activeTenantId: number, activeSessionId: number) => {
    const data = await apiRequest<{
      name: string;
      format?: SessionRecord["format"];
      play_type?: PlayType;
      tournament_format?: SessionRecord["tournament_format"];
      team_assignment_mode?: SessionRecord["team_assignment_mode"];
      tournament_settings?: SessionRecord["tournament_settings"];
      teams_locked_at?: string | null;
      public_token: string;
      can_correct_results?: boolean;
      bracket_state: { stage?: string; waiting_winner_teams?: number[][]; waiting_loser_teams?: number[][] } | null;
      players: PlayerRecord[];
      teams?: SessionTeamRecord[];
      courts?: CourtRecord[];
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
        status: match.status === "queued" ? match.court_id || match.scheduled_at ? "Ready" : "Queued" : match.status === "ongoing" ? "Ongoing" : match.status === "cancelled" ? "Cancelled" : "Completed",
        scoreA: match.score_a,
        scoreB: match.score_b,
        startedAt: match.started_at ? new Date(match.started_at).getTime() : undefined,
        completedAt: match.completed_at ? new Date(match.completed_at).getTime() : undefined,
        durationSeconds: match.duration_seconds ?? undefined,
        winner: match.winner === "team_a" ? "Team A" : match.winner === "team_b" ? "Team B" : undefined,
        bracket: match.bracket === "winner" ? "Winner" : match.bracket === "loser" ? "Loser" : match.bracket === "final" ? "Final" : match.bracket === "reset" ? "Reset" : match.bracket === "group" ? "Group" : match.bracket === "third_place" ? "Third place" : undefined,
        courtId: match.court_id ?? undefined,
        courtName: match.court?.name,
        scheduledAt: match.scheduled_at ?? undefined,
        estimatedDurationMinutes: match.estimated_duration_minutes ?? 30,
        completionType: match.completion_type ?? "normal",
        resultNote: match.result_note,
        gamesWonA: match.games?.filter((game) => game.winner === "team_a").length ?? 0,
        gamesWonB: match.games?.filter((game) => game.winner === "team_b").length ?? 0,
        gamesCount: match.games?.length ?? 0,
        gameScores: match.games?.map((game) => `${game.score_a}–${game.score_b}`) ?? [],
      }));

    setPlayers(data.players.map((player) => player.name));
    setPlayerRecords(data.players);
    setMatches(mappedMatches);
    setSessionName(data.name);
    setCanCorrectResults(data.can_correct_results ?? false);
    const formatAvailable = data.format === "tournament" || data.format === "open_play";
    setSessionFormatAvailable(formatAvailable);
    setSessionFormat(data.format === "open_play" ? "open_play" : "tournament");
    const typeAvailable = data.play_type === "singles" || data.play_type === "doubles";
    setPlayTypeAvailable(typeAvailable);
    setPlayType(data.play_type === "singles" ? "singles" : "doubles");
    setTournamentFormat(data.tournament_format ?? "double_elimination");
    setRoundRobinType(data.tournament_settings?.round_robin_type ?? "full");
    setMatchesPerCompetitor(data.tournament_settings?.matches_per_competitor ?? 3);
    setNumberOfRounds(data.tournament_settings?.number_of_rounds ?? 5);
    setInitialPairing(data.tournament_settings?.initial_pairing ?? "random");
    setSwissTiebreaker(data.tournament_settings?.swiss_tiebreaker ?? "buchholz");
    setNumberOfGroups(data.tournament_settings?.number_of_groups ?? 2);
    setQualifiersPerGroup(data.tournament_settings?.qualifiers_per_group ?? 2);
    setGroupSchedule(data.tournament_settings?.group_round_robin_type ?? "full");
    setGroupMatchesPerCompetitor(data.tournament_settings?.group_matches_per_competitor ?? 3);
    setGroupAllocationMode(data.tournament_settings?.group_assignment_mode ?? "random");
    setManualGroupAssignments(data.tournament_settings?.manual_group_assignments ?? {});
    setPointsPerGame(data.tournament_settings?.points_per_game ?? 0);
    setBestOf(data.tournament_settings?.best_of ?? 1);
    setPlayoffQualifiers(data.tournament_settings?.playoff_qualifiers ?? 0);
    setThirdPlaceMatch(data.tournament_settings?.third_place_match ?? false);
    setWinByTwo(data.tournament_settings?.win_by_two ?? false);
    setTeamAssignmentMode(data.team_assignment_mode ?? "random");
    setSessionTeams(data.teams ?? []);
    setCourts(data.courts ?? []);
    setTeamsLockedAt(data.teams_locked_at ?? null);
    setPublicToken(data.public_token);
    setRound(mappedMatches.reduce((latest, match) => Math.max(latest, match.round), 0));
    setWaitingWinnerTeams((data.bracket_state?.waiting_winner_teams ?? []).map(toTeam));
    setWaitingLoserTeams((data.bracket_state?.waiting_loser_teams ?? []).map(toTeam));
    setBracketStage(data.bracket_state?.stage ?? null);
    if (data.format === "open_play" || (data.format === "tournament" && (data.tournament_format === "round_robin" || data.tournament_format === "swiss" || data.tournament_format === "group_knockout"))) {
      setStandings(await apiRequest<StandingsRecord[]>(`tenants/${activeTenantId}/sessions/${activeSessionId}/standings`));
    } else {
      setStandings([]);
    }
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

  const activeMatches = matches.filter((m) => m.status === "Queued" || m.status === "Ready" || m.status === "Ongoing");
  const queuedMatches = matches.filter((m) => m.status === "Queued" || m.status === "Ready");
  const ongoingMatches = matches.filter((m) => m.status === "Ongoing");
  const completedMatches = matches.filter((m) => m.status === "Completed");
  const lastResultMatch = matches.find((m) => m.id === lastResultMatchId && m.status === "Completed");
  const busyPlayers = new Set(activeMatches.flatMap((m) => [...m.a, ...m.b]));
  const availablePlayers = players.filter((p) => !busyPlayers.has(p));
  const assignedTeamPlayerIds = new Set(sessionTeams.flatMap((team) => team.players.map((player) => player.id)));
  const unassignedCheckedInPlayers = playerRecords.filter((player) => player.checked_in !== false && !assignedTeamPlayerIds.has(player.id));
  const checkedInPlayerRecords = playerRecords.filter((player) => player.checked_in !== false);
  const availableCheckedInPlayers = checkedInPlayerRecords.filter((player) => !busyPlayers.has(player.name));
  const playersPerSide = playType === "singles" ? 1 : 2;
  const playersPerMatch = playersPerSide * 2;
  const sideLabel = playType === "singles" ? "PLAYER" : "TEAM";
  const bracketEntryLabel = playType === "singles" ? "players" : "teams";
  const groupNames = Array.from({ length: numberOfGroups }, (_, index) => String.fromCharCode(65 + index));
  const groupEntryOptions = playType === "doubles"
    ? sessionTeams.map((team) => {
        const ids = team.players.map((player) => player.id).sort((a, b) => a - b);
        return { key: ids.join(":"), label: team.name };
      })
    : checkedInPlayerRecords.map((player) => ({ key: String(player.id), label: player.name }));

  useEffect(() => {
    if (ongoingMatches.length === 0) return;
    const timerId = window.setInterval(() => setNow(Date.now()), 1000);
    return () => window.clearInterval(timerId);
  }, [ongoingMatches.length]);

  useEffect(() => {
    if ((page !== "display" && page !== "standings" && page !== "overview" && page !== "courts") || tenantId === null || sessionId === null) return;
    const refreshId = window.setInterval(() => {
      refreshWorkspace(tenantId, sessionId).catch((error: unknown) => {
        setNotice(error instanceof Error ? error.message : "Live court data could not be refreshed.");
      });
    }, 4000);
    return () => window.clearInterval(refreshId);
  }, [page, tenantId, sessionId, refreshWorkspace]);

  useEffect(() => {
    if (page !== "reports" || tenantId === null || sessionId === null) return;
    let cancelled = false;
    setReportBusy(true);
    apiRequest<{ rows: Record<string, string | number | null>[] }>(`tenants/${tenantId}/sessions/${sessionId}/reports?type=${reportType}`)
      .then((data) => { if (!cancelled) setReportRows(data.rows); })
      .catch((error: unknown) => { if (!cancelled) setNotice(error instanceof Error ? error.message : "Could not create report."); })
      .finally(() => { if (!cancelled) setReportBusy(false); });
    return () => { cancelled = true; };
  }, [page, tenantId, sessionId, reportType]);

  useEffect(() => {
    if (page !== "audit" || tenantId === null || sessionId === null) return;
    let cancelled = false;
    apiRequest<AuditEvent[]>(`tenants/${tenantId}/sessions/${sessionId}/audit-log`)
      .then((data) => { if (!cancelled) setAuditEvents(data); })
      .catch((error: unknown) => { if (!cancelled) setNotice(error instanceof Error ? error.message : "Could not load organizer activity."); });
    return () => { cancelled = true; };
  }, [page, tenantId, sessionId]);

  const currentRoundMatches = matches.filter((m) => m.round === round && m.status !== "Cancelled");
  const groupStageActive = tournamentFormat === "group_knockout" && matches.some((match) => match.bracket === "Group") && !matches.some((match) => match.bracket !== "Group");
  const roundComplete = currentRoundMatches.length > 0 && currentRoundMatches.every((m) => m.status === "Completed");
  const completedBracketMatches = currentRoundMatches.filter((m) => m.status === "Completed" && m.bracket !== "Final" && m.bracket !== "Reset" && m.bracket !== "Third place");
  const roundWinnerTeams = completedBracketMatches.filter((m) => m.bracket !== "Loser").flatMap((m) =>
    m.winner === "Team A" ? [m.a] : m.winner === "Team B" ? [m.b] : []
  );
  const roundLoserBracketWinners = completedBracketMatches.filter((m) => m.bracket === "Loser").flatMap((m) =>
    m.winner === "Team A" ? [m.a] : m.winner === "Team B" ? [m.b] : []
  );
  const roundDroppedTeams = tournamentFormat === "single_elimination" ? [] : completedBracketMatches.filter((m) => m.bracket !== "Loser").flatMap((m) =>
    m.winner === "Team A" ? [m.b] : m.winner === "Team B" ? [m.a] : []
  );
  const winnerTeams = [...waitingWinnerTeams, ...roundWinnerTeams].filter((team) => team.every((p) => players.includes(p)));
  const loserTeams = [...waitingLoserTeams, ...roundLoserBracketWinners, ...roundDroppedTeams].filter((team) => team.every((p) => players.includes(p)));
  const winnerQueue = winnerTeams.flat();
  const loserQueue = loserTeams.flat();
  const grandFinalReady = tournamentFormat === "double_elimination" && roundComplete && winnerTeams.length === 1 && loserTeams.length === 1;
  const singleEliminationFinalReady = (tournamentFormat === "single_elimination" || tournamentFormat === "group_knockout" || (bracketStage === "playoff" && ["round_robin", "swiss"].includes(tournamentFormat))) && roundComplete && winnerTeams.length === 2;
  const grandFinalMatch = matches.find((m) => m.bracket === "Final");
  const resetFinalMatch = matches.find((m) => m.bracket === "Reset");
  const thirdPlaceGame = matches.find((m) => m.bracket === "Third place");
  const resetIsRequired = tournamentFormat === "double_elimination" && grandFinalMatch?.status === "Completed" && grandFinalMatch.winner === "Team B";
  const activeResetFinalMatch = resetIsRequired ? resetFinalMatch : undefined;
  const swissComplete = sessionFormat === "tournament" && tournamentFormat === "swiss" && round >= numberOfRounds && roundComplete && playoffQualifiers < 2;
  const roundRobinComplete = sessionFormat === "tournament" && tournamentFormat === "round_robin" && round > 0 && matches.filter((match) => match.status !== "Cancelled").every((match) => match.status === "Completed") && !matches.some((match) => match.bracket === "Winner" || match.bracket === "Final");
  const playoffFinalComplete = grandFinalMatch?.status === "Completed" && ["round_robin", "swiss"].includes(tournamentFormat);
  const tournamentDecisionComplete = swissComplete || roundRobinComplete || playoffFinalComplete || (activeResetFinalMatch
    ? activeResetFinalMatch.status === "Completed"
    : grandFinalMatch?.status === "Completed" && (tournamentFormat === "single_elimination" || tournamentFormat === "group_knockout" || grandFinalMatch.winner === "Team A"));
  const tournamentComplete = tournamentDecisionComplete && (!thirdPlaceGame || thirdPlaceGame.status === "Completed");
  const decidingMatch = activeResetFinalMatch ?? grandFinalMatch;
  const championTeam = tournamentComplete
    ? swissComplete || roundRobinComplete ? standings[0]?.player_names ?? [] : decidingMatch?.winner === "Team A" ? decidingMatch.a : decidingMatch?.b
    : null;
  const openPlayChampion = sessionFormat === "open_play"
    && sessions.find((session) => session.id === sessionId)?.status === "completed"
    && completedMatches.length > 0
    ? standings[0]?.player_names ?? []
    : null;
  const canAdvanceQueues = roundComplete && !tournamentComplete &&
    sessionFormat === "tournament" &&
    (tournamentFormat === "single_elimination" || tournamentFormat === "double_elimination" || tournamentFormat === "group_knockout" || (bracketStage === "playoff" && ["round_robin", "swiss"].includes(tournamentFormat))) &&
    (tournamentFormat === "single_elimination" || tournamentFormat === "group_knockout" || bracketStage === "playoff" ? winnerTeams.length >= 2 : winnerTeams.length >= 2 || loserTeams.length >= 2 || grandFinalReady);

  const pageTitle: Record<Page, string> = {
    overview: "Overview",
    players: "Player Management",
    matchmaking: "Random Matchmaking",
    games: "Game Management",
    courts: "Courts & schedule",
    queues: "Winner & Loser Queues",
    standings: "Standings",
    reports: "Reports & exports",
    audit: "Organizer activity",
    history: "Match History",
    display: "Live Court Display",
    subscription: "Subscription",
  };

  function flash(message: string) {
    setNotice(message);
    window.setTimeout(() => setNotice(""), 2800);
  }

  function exportReportCsv() {
    if (reportRows.length === 0) return;
    const columns = Object.keys(reportRows[0]);
    const csvCell = (value: unknown) => `"${String(value ?? "").replaceAll('"', '""')}"`;
    const csv = [columns.map(csvCell).join(","), ...reportRows.map((row) => columns.map((column) => csvCell(row[column])).join(","))].join("\r\n");
    const url = URL.createObjectURL(new Blob([`\uFEFF${csv}`], { type: "text/csv;charset=utf-8" }));
    const link = document.createElement("a");
    link.href = url;
    link.download = `court-flow-${reportType}-${sessionId}.csv`;
    document.body.append(link);
    link.click();
    link.remove();
    window.setTimeout(() => URL.revokeObjectURL(url), 1000);
  }

  function printReportPdf() {
    if (reportRows.length === 0) return;
    const columns = Object.keys(reportRows[0]);
    const htmlEscape = (value: unknown) => String(value ?? "").replace(/[&<>"']/g, (char) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[char] ?? char);
    const reportWindow = window.open("", "_blank");
    if (!reportWindow) return flash("Allow pop-ups to print this report as a PDF.");
    const headingText = `${sessionName} · ${reportType.replaceAll("_", " ")}`;
    const table = `<table><thead><tr>${columns.map((column) => `<th>${htmlEscape(column.replaceAll("_", " "))}</th>`).join("")}</tr></thead><tbody>${reportRows.map((row) => `<tr>${columns.map((column) => `<td>${htmlEscape(row[column])}</td>`).join("")}</tr>`).join("")}</tbody></table>`;
    reportWindow.document.write(`<!doctype html><html><head><title>${htmlEscape(headingText)}</title><style>body{font:14px Arial,sans-serif;color:#17251e;padding:28px}h1{font-size:22px}p{color:#68766e}table{border-collapse:collapse;width:100%;margin-top:20px}th,td{border:1px solid #d8dfd9;padding:8px;text-align:left}th{background:#eff3ef;text-transform:uppercase;font-size:11px}@media print{body{padding:0}}</style></head><body><h1>${htmlEscape(headingText)}</h1><p>Generated ${new Date().toLocaleString()}</p>${table}<script>window.onload=()=>window.print()</script></body></html>`);
    reportWindow.document.close();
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

  async function updatePlayerCheckIn(player: PlayerRecord) {
    if (tenantId === null || sessionId === null) return flash("Choose an active workspace first.");
    try {
      await apiRequest(`tenants/${tenantId}/sessions/${sessionId}/players/${player.id}`, {
        method: "PATCH",
        body: JSON.stringify({ checked_in: player.checked_in === false }),
      });
      await refreshWorkspace(tenantId, sessionId);
      flash(player.checked_in === false ? `${player.name} checked in.` : `${player.name} marked not checked in.`);
    } catch (error) {
      flash(error instanceof Error ? error.message : "Could not update player check-in.");
    }
  }

  async function shuffleTeams() {
    if (tenantId === null || sessionId === null) return flash("Choose an active workspace first.");
    setTeamBusy(true);
    try {
      await apiRequest(`tenants/${tenantId}/sessions/${sessionId}/teams/shuffle`, { method: "POST" });
      await refreshWorkspace(tenantId, sessionId);
      flash("Random teams created. Review them before locking.");
    } catch (error) {
      flash(error instanceof Error ? error.message : "Could not shuffle teams.");
    } finally {
      setTeamBusy(false);
    }
  }

  async function createManualTeam() {
    if (tenantId === null || sessionId === null) return flash("Choose an active workspace first.");
    if (!manualPlayerA || !manualPlayerB) return flash("Choose two checked-in players.");
    if (manualPlayerA === manualPlayerB) return flash("A player cannot be assigned twice to the same team.");
    setTeamBusy(true);
    try {
      await apiRequest(`tenants/${tenantId}/sessions/${sessionId}/teams`, {
        method: "POST",
        body: JSON.stringify({ player_ids: [manualPlayerA, manualPlayerB] }),
      });
      setManualPlayerA("");
      setManualPlayerB("");
      await refreshWorkspace(tenantId, sessionId);
      flash("Manual team created.");
    } catch (error) {
      flash(error instanceof Error ? error.message : "Could not create team.");
    } finally {
      setTeamBusy(false);
    }
  }

  async function removeTeam(teamId: number) {
    if (tenantId === null || sessionId === null) return flash("Choose an active workspace first.");
    setTeamBusy(true);
    try {
      await apiRequest(`tenants/${tenantId}/sessions/${sessionId}/teams/${teamId}`, { method: "DELETE" });
      await refreshWorkspace(tenantId, sessionId);
      flash("Team removed; its players are available for reassignment.");
    } catch (error) {
      flash(error instanceof Error ? error.message : "Could not remove team.");
    } finally {
      setTeamBusy(false);
    }
  }

  async function saveTeamPlayers(team: SessionTeamRecord) {
    if (!tenantId || !sessionId || !editingPlayerA || !editingPlayerB) return flash("Choose two players for this team.");
    setTeamBusy(true);
    try {
      await apiRequest(`tenants/${tenantId}/sessions/${sessionId}/teams/${team.id}`, {
        method: "PATCH",
        body: JSON.stringify({ player_ids: [editingPlayerA, editingPlayerB] }),
      });
      setEditingTeamId(null);
      await refreshWorkspace(tenantId, sessionId);
      flash("Team members updated.");
    } catch (error) {
      flash(error instanceof Error ? error.message : "Could not update this team.");
    } finally { setTeamBusy(false); }
  }

  async function renameTeam(team: SessionTeamRecord, name: string) {
    if (tenantId === null || sessionId === null || !name.trim()) return;
    try {
      await apiRequest(`tenants/${tenantId}/sessions/${sessionId}/teams/${team.id}`, {
        method: "PATCH",
        body: JSON.stringify({ name: name.trim(), player_ids: team.players.map((player) => player.id) }),
      });
      await refreshWorkspace(tenantId, sessionId);
    } catch (error) {
      flash(error instanceof Error ? error.message : "Could not rename team.");
    }
  }

  async function lockTeams() {
    if (tenantId === null || sessionId === null) return flash("Choose an active workspace first.");
    setTeamBusy(true);
    try {
      await apiRequest(`tenants/${tenantId}/sessions/${sessionId}/teams/lock`, { method: "POST" });
      await refreshWorkspace(tenantId, sessionId);
      flash("Teams locked. Tournament pairings are ready to generate.");
    } catch (error) {
      flash(error instanceof Error ? error.message : "Could not lock teams.");
    } finally {
      setTeamBusy(false);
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
      flash(currentSession?.status === "active" && currentSession.format === "open_play"
        ? "Session closed. Its champion is in the completed session's standings and report."
        : "New session started.");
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
      const result = await apiRequest<{ reset_match: ApiMatchRecord | null; next_matches?: ApiMatchRecord[]; match_completed?: boolean; games_won?: { team_a: number; team_b: number } }>(
        `tenants/${tenantId}/sessions/${sessionId}/matches/${matchId}/end`,
        { method: "POST" },
      );
      await refreshWorkspace(tenantId, sessionId);
      flash(!result.match_completed
        ? `Game completed · ${result.games_won?.team_a ?? 0}–${result.games_won?.team_b ?? 0} games. Start the next game in this match.`
        : result.reset_match
        ? "Grand final reset created."
        : result.next_matches?.length
          ? `Game completed. ${result.next_matches.length} next match(es) generated automatically.`
          : "Game completed.");
    } catch (error) {
      flash(error instanceof Error ? error.message : "Could not end the game.");
    }
  }

  async function setMatchResultByAward(matchId: number, winner: "team_a" | "team_b", type: "forfeit" | "walkover") {
    if (!tenantId || !sessionId) return;
    try {
      await apiRequest(`tenants/${tenantId}/sessions/${sessionId}/matches/${matchId}/forfeit`, {
        method: "POST",
        body: JSON.stringify({ winner, type }),
      });
      await refreshWorkspace(tenantId, sessionId);
      flash(`${type === "forfeit" ? "Forfeit" : "Walkover"} result recorded.`);
    } catch (error) { flash(error instanceof Error ? error.message : "Could not record that result."); }
  }

  async function cancelOpenPlayMatch(matchId: number) {
    if (!tenantId || !sessionId) return;
    try {
      await apiRequest(`tenants/${tenantId}/sessions/${sessionId}/matches/${matchId}/cancel`, { method: "POST" });
      await refreshWorkspace(tenantId, sessionId);
      flash("Queued Open Play match cancelled.");
    } catch (error) { flash(error instanceof Error ? error.message : "Could not cancel this match."); }
  }

  async function saveCorrectedResult(matchId: number) {
    if (!tenantId || !sessionId || !correctionNote.trim()) return flash("Add a correction note before saving.");
    try {
      await apiRequest(`tenants/${tenantId}/sessions/${sessionId}/matches/${matchId}/correct-result`, {
        method: "POST",
        body: JSON.stringify({ score_a: correctedScoreA, score_b: correctedScoreB, note: correctionNote.trim() }),
      });
      setCorrectingMatchId(null);
      setCorrectionNote("");
      await refreshWorkspace(tenantId, sessionId);
      flash("Result corrected and added to the audit log.");
    } catch (error) { flash(error instanceof Error ? error.message : "Could not correct the result."); }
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

  async function updateTournamentFormat(format: NonNullable<SessionRecord["tournament_format"]>) {
    if (tenantId === null || sessionId === null) return flash("Choose an active workspace first.");
    setFormatSaving(true);
    try {
      const session = await apiRequest<SessionRecord>(`tenants/${tenantId}/sessions/${sessionId}`, {
        method: "PATCH",
        body: JSON.stringify({ tournament_format: format }),
      });
      setTournamentFormat(session.tournament_format ?? format);
      flash("Tournament format saved.");
    } catch (error) {
      flash(error instanceof Error ? error.message : "Could not update tournament format.");
    } finally {
      setFormatSaving(false);
    }
  }

  async function updateRoundRobinSettings(type: "full" | "mini" | "double", matchCount = matchesPerCompetitor) {
    if (tenantId === null || sessionId === null) return flash("Choose an active workspace first.");
    setFormatSaving(true);
    try {
      const settings = { round_robin_type: type, matches_per_competitor: matchCount };
      await apiRequest<SessionRecord>(`tenants/${tenantId}/sessions/${sessionId}`, {
        method: "PATCH",
        body: JSON.stringify({ tournament_settings: settings }),
      });
      setRoundRobinType(type);
      setMatchesPerCompetitor(matchCount);
      flash("Round Robin settings saved.");
    } catch (error) {
      flash(error instanceof Error ? error.message : "Could not update Round Robin settings.");
    } finally {
      setFormatSaving(false);
    }
  }

  async function updateSwissSettings(pairing: "random" | "seeded", rounds = numberOfRounds, tiebreaker = swissTiebreaker) {
    if (tenantId === null || sessionId === null) return flash("Choose an active workspace first.");
    setFormatSaving(true);
    try {
      await apiRequest<SessionRecord>(`tenants/${tenantId}/sessions/${sessionId}`, {
        method: "PATCH",
        body: JSON.stringify({ tournament_settings: { initial_pairing: pairing, number_of_rounds: rounds, swiss_tiebreaker: tiebreaker } }),
      });
      setInitialPairing(pairing);
      setNumberOfRounds(rounds);
      setSwissTiebreaker(tiebreaker);
      flash("Swiss settings saved.");
    } catch (error) {
      flash(error instanceof Error ? error.message : "Could not update Swiss settings.");
    } finally {
      setFormatSaving(false);
    }
  }

  async function updateGroupSettings(settings: NonNullable<SessionRecord["tournament_settings"]>) {
    if (tenantId === null || sessionId === null) return flash("Choose an active workspace first.");
    setFormatSaving(true);
    try {
      await apiRequest<SessionRecord>(`tenants/${tenantId}/sessions/${sessionId}`, {
        method: "PATCH",
        body: JSON.stringify({ tournament_settings: settings }),
      });
      setNumberOfGroups(settings.number_of_groups ?? numberOfGroups);
      setQualifiersPerGroup(settings.qualifiers_per_group ?? qualifiersPerGroup);
      setGroupSchedule(settings.group_round_robin_type ?? groupSchedule);
      setGroupMatchesPerCompetitor(settings.group_matches_per_competitor ?? groupMatchesPerCompetitor);
      setGroupAllocationMode(settings.group_assignment_mode ?? groupAllocationMode);
      setManualGroupAssignments(settings.manual_group_assignments ?? manualGroupAssignments);
      flash("Group stage settings saved.");
    } catch (error) {
      flash(error instanceof Error ? error.message : "Could not update group stage settings.");
    } finally {
      setFormatSaving(false);
    }
  }

  async function updateScoringSettings(target = pointsPerGame, requireTwo = winByTwo, matchFormat = bestOf) {
    if (tenantId === null || sessionId === null) return flash("Choose an active workspace first.");
    setFormatSaving(true);
    try {
      await apiRequest<SessionRecord>(`tenants/${tenantId}/sessions/${sessionId}`, {
        method: "PATCH",
        body: JSON.stringify({ tournament_settings: { points_per_game: target || null, win_by_two: requireTwo, best_of: matchFormat } }),
      });
      setPointsPerGame(target);
      setWinByTwo(requireTwo);
      setBestOf(matchFormat);
      flash("Scoring rules saved.");
    } catch (error) {
      flash(error instanceof Error ? error.message : "Could not update scoring rules.");
    } finally { setFormatSaving(false); }
  }

  async function updatePlayoffSettings(qualifiers = playoffQualifiers, thirdPlace = thirdPlaceMatch) {
    if (tenantId === null || sessionId === null) return flash("Choose an active workspace first.");
    setFormatSaving(true);
    try {
      await apiRequest<SessionRecord>(`tenants/${tenantId}/sessions/${sessionId}`, {
        method: "PATCH",
        body: JSON.stringify({ tournament_settings: { playoff_qualifiers: qualifiers, third_place_match: thirdPlace } }),
      });
      setPlayoffQualifiers(qualifiers);
      setThirdPlaceMatch(thirdPlace);
      flash("Playoff settings saved.");
    } catch (error) {
      flash(error instanceof Error ? error.message : "Could not update playoff settings.");
    } finally { setFormatSaving(false); }
  }

  async function generateMatches() {
    if (round > 0) return flash("The opening round has started. Use the winner and loser queues for later rounds.");
    if (sessionFormat === "tournament" && playType === "doubles" && !teamsLockedAt) return flash("Preview and lock doubles teams before generating the tournament.");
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

  async function createManualMatch() {
    if (!tenantId || !sessionId) return flash("Choose an active workspace first.");
    if (manualMatchA.length !== playersPerSide || manualMatchB.length !== playersPerSide || [...manualMatchA, ...manualMatchB].some((id) => !id)) {
      return flash(`Select ${playersPerSide * 2} available players for this match.`);
    }
    try {
      await apiRequest(`tenants/${tenantId}/sessions/${sessionId}/matches/manual`, {
        method: "POST",
        body: JSON.stringify({ team_a: manualMatchA, team_b: manualMatchB }),
      });
      setManualMatchA([]);
      setManualMatchB([]);
      await refreshWorkspace(tenantId, sessionId);
      flash("Manual match assigned.");
    } catch (error) {
      flash(error instanceof Error ? error.message : "Could not assign this match.");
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

  async function createCourt() {
    if (!tenantId || !sessionId || !newCourtName.trim()) return flash("Enter a court name first.");
    try {
      await apiRequest(`tenants/${tenantId}/sessions/${sessionId}/courts`, { method: "POST", body: JSON.stringify({ name: newCourtName.trim() }) });
      setNewCourtName("");
      await refreshWorkspace(tenantId, sessionId);
      flash("Court added.");
    } catch (error) { flash(error instanceof Error ? error.message : "Could not add court."); }
  }

  async function updateCourt(court: CourtRecord, updates: Partial<Pick<CourtRecord, "name" | "is_available">>) {
    if (!tenantId || !sessionId) return;
    try {
      await apiRequest(`tenants/${tenantId}/sessions/${sessionId}/courts/${court.id}`, { method: "PATCH", body: JSON.stringify(updates) });
      await refreshWorkspace(tenantId, sessionId);
    } catch (error) { flash(error instanceof Error ? error.message : "Could not update court."); }
  }

  async function deleteCourt(court: CourtRecord) {
    if (!tenantId || !sessionId) return;
    try {
      await apiRequest(`tenants/${tenantId}/sessions/${sessionId}/courts/${court.id}`, { method: "DELETE" });
      await refreshWorkspace(tenantId, sessionId);
      flash("Court removed.");
    } catch (error) { flash(error instanceof Error ? error.message : "Could not remove court."); }
  }

  async function autoAssignCourts() {
    if (!tenantId || !sessionId) return;
    try {
      const result = await apiRequest<{ count: number }>(`tenants/${tenantId}/sessions/${sessionId}/matches/auto-assign-courts`, { method: "POST" });
      await refreshWorkspace(tenantId, sessionId);
      flash(`${result.count} queued match(es) assigned to courts.`);
    } catch (error) { flash(error instanceof Error ? error.message : "Could not assign courts."); }
  }

  async function updateMatchSchedule(match: Match, values: { court_id?: number | null; scheduled_at?: string | null; estimated_duration_minutes?: number }) {
    if (!tenantId || !sessionId) return;
    try {
      await apiRequest(`tenants/${tenantId}/sessions/${sessionId}/matches/${match.id}/schedule`, {
        method: "POST",
        body: JSON.stringify(values),
      });
      await refreshWorkspace(tenantId, sessionId);
      flash("Match schedule saved.");
    } catch (error) { flash(error instanceof Error ? error.message : "Could not save match schedule."); }
  }

  function stat(label: string, value: number | string, note: string, icon: string) {
    return <div className="stat-card"><div className="stat-top"><span>{label}</span><span className="stat-icon">{icon}</span></div><div className="stat-value">{value}</div><div className="stat-note">{note}</div></div>;
  }

  function matchCard(match: Match) {
    const sideLabel = playType === "singles" ? "PLAYER" : "TEAM";
    const scoreTargetReached = pointsPerGame === 0 || Math.max(match.scoreA, match.scoreB) >= pointsPerGame;
    const winMarginReached = !winByTwo || Math.abs(match.scoreA - match.scoreB) >= 2;
    return <div className="match-card" key={match.id}>
      <div className="match-top"><span>MATCH {match.displayNumber} · ROUND {match.round}{match.bracket === "Final" ? ["single_elimination", "group_knockout"].includes(tournamentFormat) ? " · FINAL" : " · CHAMPIONSHIP FINAL" : match.bracket === "Reset" ? " · GRAND FINAL RESET" : match.bracket === "Third place" ? " · THIRD-PLACE MATCH" : match.bracket ? ` · ${match.bracket.toUpperCase()} BRACKET` : " · RANDOM OPENING"}</span><span className={`pill ${match.status.toLowerCase()}`}>{match.status}</span></div>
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
      {bestOf > 1 && <div className="match-elapsed">GAMES · {match.gamesWonA}–{match.gamesWonB} of {bestOf}{match.gamesCount ? ` · ${match.gameScores.join(", ")}` : ""}</div>}
      {(match.courtName || match.scheduledAt) && <div className="match-elapsed">{match.courtName ? `${match.courtName} · ` : ""}{match.scheduledAt ? new Date(match.scheduledAt).toLocaleString() : "Court assigned"}</div>}
      {match.status === "Ongoing" && match.startedAt !== undefined && <div className="match-elapsed">ELAPSED · {formatElapsedTime(match.startedAt, now)}</div>}
      {match.status === "Completed" && <div className="winner-note">Winner: <strong>{match.winner === "Team A" ? `${sideLabel} A` : `${sideLabel} B`}</strong> · Final score {match.scoreA}–{match.scoreB}{match.completionType && match.completionType !== "normal" ? ` · ${match.completionType}${match.resultNote ? `: ${match.resultNote}` : ""}` : ""}</div>}
      {match.status === "Cancelled" && <div className="winner-note">Match cancelled{match.resultNote ? ` · ${match.resultNote}` : ""}</div>}
      {(match.status === "Queued" || match.status === "Ready" || match.status === "Ongoing") && <div className="match-actions">
        {(match.status === "Queued" || match.status === "Ready") && <button className="button button-light button-small" onClick={() => startMatch(match.id)}>Start match</button>}
        {match.status === "Ongoing" && <><button className="button button-primary button-small" onClick={() => endMatch(match.id)} disabled={match.scoreA === match.scoreB || !scoreTargetReached || !winMarginReached}>End game</button>{match.scoreA === match.scoreB ? <span className="score-hint">Scores can’t be tied.</span> : !scoreTargetReached ? <span className="score-hint">First to {pointsPerGame} points.</span> : !winMarginReached ? <span className="score-hint">Win by two.</span> : null}</>}
        <details className="match-result-options"><summary>More result options</summary><button className="text-button" onClick={() => void setMatchResultByAward(match.id, "team_a", "forfeit")}>Forfeit · {sideLabel} A wins</button><button className="text-button" onClick={() => void setMatchResultByAward(match.id, "team_b", "forfeit")}>Forfeit · {sideLabel} B wins</button><button className="text-button" onClick={() => void setMatchResultByAward(match.id, "team_a", "walkover")}>Walkover · {sideLabel} A wins</button><button className="text-button" onClick={() => void setMatchResultByAward(match.id, "team_b", "walkover")}>Walkover · {sideLabel} B wins</button>{(match.status === "Queued" || match.status === "Ready") && <button className="text-button" onClick={() => void cancelOpenPlayMatch(match.id)}>{sessionFormat === "tournament" ? "Cancel and requeue competitors" : "Cancel queued match"}</button>}</details>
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
        {stat("TOURNAMENT FORMAT", sessionFormat === "open_play" ? "Open Play" : tournamentFormat.replaceAll("_", " "), `${playType === "singles" ? "Singles" : "Doubles"} · round ${round}`, "♜")}
        {stat("TOURNAMENT PROGRESS", `${completedMatches.length}/${matches.length}`, matches.length ? `${Math.round(completedMatches.length / matches.length * 100)}% matches complete` : "No matches yet", "↗")}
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
      {(sessionFormat === "open_play" || tournamentFormat === "round_robin" || tournamentFormat === "swiss" || tournamentFormat === "group_knockout") && <section className="panel section-gap"><div className="panel-heading"><h3>{sessionFormat === "open_play" ? "Open Play leaderboard" : tournamentFormat === "group_knockout" ? "Group leaders" : "Tournament standings"}</h3><button className="button button-light button-small" onClick={() => setPage("standings")}>Full standings →</button></div>{standings.length ? <div className="info-list">{standings.slice(0, 3).map((entry) => <InfoRow key={entry.competitor_id} icon={String(entry.rank)} title={`${entry.group ? `${entry.group} · ` : ""}${entry.name}`} detail={`${entry.wins} wins · ${entry.losses} losses · ${entry.matches_played} played`} />)}</div> : <Empty>Standings will appear after match results are recorded.</Empty>}</section>}
      <section className="panel quick-panel"><div className="panel-heading"><h3>Quick actions</h3><span>Session tools</span></div><div className="quick-actions">
        <button className="button button-light" onClick={() => setPage("players")}>＋ Add players</button>
        <button className="button button-light" onClick={() => setPage("matchmaking")}>⤨ Create matchups</button>
        <button className="button button-light" onClick={() => setPage("courts")}>▣ Courts & schedule</button>
        <button className="button button-light" onClick={() => setPage("reports")}>▧ Reports</button>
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
        <div className="table-wrap"><table><thead><tr><th>PLAYER</th><th>CHECK-IN</th><th>SESSION STATUS</th><th>GAMES PLAYED</th><th>ACTION</th></tr></thead><tbody>
          {playerRecords.filter((player) => player.name.toLowerCase().includes(search.toLowerCase())).map((player) => <tr key={player.id}><td><strong>{player.name}</strong></td><td><button className="text-button" disabled={Boolean(teamsLockedAt) || round > 0} onClick={() => void updatePlayerCheckIn(player)}>{player.checked_in === false ? "Check in" : "Checked in"}</button></td><td><span className={`pill ${busyPlayers.has(player.name) ? "ongoing" : "completed"}`}>{busyPlayers.has(player.name) ? "Assigned" : player.checked_in === false ? "Not checked in" : "Available"}</span></td><td>{completedMatches.filter((m) => [...m.a, ...m.b].includes(player.name)).length}</td><td><button className="text-button" disabled={busyPlayers.has(player.name) || assignedTeamPlayerIds.has(player.id)} onClick={() => removePlayer(player.name)}>Remove</button></td></tr>)}
        </tbody></table></div>
      </section>
      {sessionFormat === "tournament" && playType === "doubles" && <section className="panel section-gap">
        <div className="panel-heading"><h3>Doubles team formation</h3><span>{teamsLockedAt ? "Teams locked" : `${sessionTeams.length} teams · ${unassignedCheckedInPlayers.length} unassigned`}</span></div>
        <p className="muted">Check players in, form pairs, review the teams, then lock them before generating the tournament. Teams stay fixed throughout tournament play.</p>
        {checkedInPlayerRecords.length % 2 === 1 && <div className="notice">Odd number checked in: {checkedInPlayerRecords.find((player) => !assignedTeamPlayerIds.has(player.id))?.name ?? "one player"} has no partner. Check in another player or mark this player not checked in before locking teams.</div>}
        {!teamsLockedAt && <div className="setting-row"><button className="button button-light" onClick={() => void shuffleTeams()} disabled={teamBusy || round > 0}>⤨ Shuffle random teams</button><span>{teamAssignmentMode === "random" ? "Random pairing" : "Manual pairing selected"}</span></div>}
        {sessionTeams.length > 0 && <div className="dashboard-columns section-gap">{sessionTeams.map((team) => <div className="info-row" key={team.id}><span className="info-icon">♙</span><div className="info-copy"><strong><input aria-label={`Team ${team.team_number} name`} defaultValue={team.name} disabled={Boolean(teamsLockedAt) || teamBusy} onBlur={(event) => { if (event.currentTarget.value !== team.name) void renameTeam(team, event.currentTarget.value); }} /></strong><span>{team.players.map((player) => player.name).join(" + ")}</span>{editingTeamId === team.id && <div className="add-player-form section-gap"><div className="field"><label htmlFor={`edit-team-a-${team.id}`}>PLAYER 1</label><select id={`edit-team-a-${team.id}`} value={editingPlayerA} onChange={(event) => setEditingPlayerA(event.target.value ? Number(event.target.value) : "")}><option value="">Choose player</option>{checkedInPlayerRecords.map((player) => <option key={player.id} value={player.id}>{player.name}</option>)}</select></div><div className="field"><label htmlFor={`edit-team-b-${team.id}`}>PLAYER 2</label><select id={`edit-team-b-${team.id}`} value={editingPlayerB} onChange={(event) => setEditingPlayerB(event.target.value ? Number(event.target.value) : "")}><option value="">Choose player</option>{checkedInPlayerRecords.filter((player) => player.id !== editingPlayerA).map((player) => <option key={player.id} value={player.id}>{player.name}</option>)}</select></div><button className="button button-primary button-small" onClick={() => void saveTeamPlayers(team)} disabled={teamBusy || !editingPlayerA || !editingPlayerB}>Save members</button><button className="button button-light button-small" onClick={() => setEditingTeamId(null)}>Cancel</button></div>}</div>{!teamsLockedAt && <><button className="text-button" disabled={teamBusy || round > 0} onClick={() => { setEditingTeamId(team.id); setEditingPlayerA(team.players[0]?.id ?? ""); setEditingPlayerB(team.players[1]?.id ?? ""); }}>Edit members</button><button className="text-button" disabled={teamBusy || round > 0} onClick={() => void removeTeam(team.id)}>Remove team</button></>}</div>)}</div>}
        {!teamsLockedAt && <div className="add-player-form section-gap">
          <div className="field"><label htmlFor="manual-player-a">MANUAL PAIR · PLAYER 1</label><select id="manual-player-a" value={manualPlayerA} onChange={(event) => setManualPlayerA(event.target.value ? Number(event.target.value) : "")}><option value="">Choose player</option>{unassignedCheckedInPlayers.map((player) => <option key={player.id} value={player.id}>{player.name}</option>)}</select></div>
          <div className="field"><label htmlFor="manual-player-b">PLAYER 2</label><select id="manual-player-b" value={manualPlayerB} onChange={(event) => setManualPlayerB(event.target.value ? Number(event.target.value) : "")}><option value="">Choose player</option>{unassignedCheckedInPlayers.filter((player) => player.id !== manualPlayerA).map((player) => <option key={player.id} value={player.id}>{player.name}</option>)}</select></div>
          <button className="button button-light" onClick={() => void createManualTeam()} disabled={teamBusy || round > 0 || !manualPlayerA || !manualPlayerB}>Create manual team</button>
        </div>}
        {!teamsLockedAt && <button className="button button-primary section-gap" onClick={() => void lockTeams()} disabled={teamBusy || round > 0 || checkedInPlayerRecords.length < 4 || checkedInPlayerRecords.length % 2 !== 0 || unassignedCheckedInPlayers.length > 0}>Lock teams</button>}
      </section>}
    </>;

    if (page === "courts") return <>
      {heading("COURT OPERATIONS", "Courts & schedule", "Manage court availability, assign match queues, and prevent overlapping bookings.", <button className="button button-primary" onClick={autoAssignCourts} disabled={!courts.some((court) => court.is_available) || !queuedMatches.some((match) => !match.courtId)}>Auto-assign queued matches</button>)}
      <div className="stats-grid">{stat("TOTAL COURTS", courts.length, "In this session", "▣")}{stat("AVAILABLE", courts.filter((court) => court.is_available).length, "Ready for assignment", "✓")}{stat("ONGOING MATCHES", ongoingMatches.length, "Currently playing", "●")}{stat("UNASSIGNED QUEUE", queuedMatches.filter((match) => !match.courtId).length, "Waiting for a court", "◷")}</div>
      <section className="panel"><div className="panel-heading"><h3>Session courts</h3><span>{courts.length} courts</span></div><div className="add-player-form"><div className="field"><label htmlFor="court-name">COURT NAME</label><input id="court-name" value={newCourtName} onChange={(event) => setNewCourtName(event.target.value)} onKeyDown={(event) => event.key === "Enter" && void createCourt()} placeholder="e.g. Court 1" /></div><button className="button button-primary" onClick={createCourt}>＋ Add court</button></div>
        {courts.length ? <div className="dashboard-columns section-gap">{courts.map((court) => <div className="info-row" key={court.id}><span className="info-icon">▣</span><div className="info-copy"><strong>{court.name}</strong><span>{court.active_matches_count ?? 0} queued or ongoing matches · {court.is_available ? "Available" : "Unavailable / maintenance"}</span></div><button className="button button-light button-small" onClick={() => void updateCourt(court, { is_available: !court.is_available })}>{court.is_available ? "Mark unavailable" : "Mark available"}</button><button className="text-button" onClick={() => void deleteCourt(court)}>Remove</button></div>)}</div> : <Empty>Add courts to enable manual or automatic match assignment.</Empty>}
      </section>
      <section className="panel section-gap"><div className="panel-heading"><h3>Match queue and scheduling</h3><span>{matches.filter((match) => match.status !== "Completed").length} active matches</span></div>
        {matches.filter((match) => match.status !== "Completed").length ? <div className="table-wrap"><table><thead><tr><th>MATCH</th><th>PLAYERS / TEAMS</th><th>COURT</th><th>SCHEDULED START</th><th>EST. MINUTES</th></tr></thead><tbody>{matches.filter((match) => match.status !== "Completed").map((match) => <tr key={match.id}><td>#{match.displayNumber} · {match.status}</td><td>{match.a.join(" + ")} vs {match.b.join(" + ")}</td><td><select aria-label={`Court for match ${match.displayNumber}`} value={match.courtId ?? ""} onChange={(event) => void updateMatchSchedule(match, { court_id: event.target.value ? Number(event.target.value) : null })}><option value="">Unassigned</option>{courts.map((court) => <option key={court.id} value={court.id} disabled={!court.is_available}>{court.name}{court.is_available ? "" : " · unavailable"}</option>)}</select></td><td><input aria-label={`Schedule match ${match.displayNumber}`} type="datetime-local" defaultValue={localDateTimeValue(match.scheduledAt)} onBlur={(event) => { const value = event.currentTarget.value; void updateMatchSchedule(match, { scheduled_at: value ? new Date(value).toISOString() : null }); }} /></td><td><input aria-label={`Estimated duration for match ${match.displayNumber}`} type="number" min={5} max={240} defaultValue={match.estimatedDurationMinutes ?? 30} onBlur={(event) => void updateMatchSchedule(match, { estimated_duration_minutes: Number(event.currentTarget.value) || 30 })} /></td></tr>)}</tbody></table></div> : <Empty>No active matches to schedule.</Empty>}
      </section>
    </>;

    if (page === "matchmaking") return <>
      {heading("MATCH GENERATION", sessionFormat === "tournament" ? `Tournament ${playType} matchups` : `Continuous ${playType} open play`, sessionFormat === "tournament"
        ? `Form and lock the tournament entries, then generate the opening round and advance through the winner and loser brackets.`
        : `Generate random ${playType} matches. After all matches in a round finish, the next round is generated automatically.`)}
      {!sessionFormatAvailable && <div className="notice">The API has not returned a session format. Run <code>php artisan migrate --force</code> in the Railway backend, then reload. This session is shown as Tournament until its format is available.</div>}
      {!playTypeAvailable && <div className="notice">The API has not returned a game type. Run <code>php artisan migrate --force</code> in the Railway backend, then reload. This session is shown as Doubles until its format is available.</div>}
      <div className="notice">{sessionFormat === "tournament"
        ? tournamentFormat === "swiss"
          ? `Swiss starts with ${initialPairing} pairings, then pairs competitors with similar standings while avoiding repeat opponents. It runs for ${numberOfRounds} rounds and does not use winner or loser brackets.`
          : tournamentFormat === "round_robin"
            ? `Round Robin schedules ${roundRobinType === "double" ? "every pairing twice" : roundRobinType === "mini" ? `${matchesPerCompetitor} matches per competitor when possible` : "every pairing once"}. Standings update from recorded results.`
            : `The opening round randomly assigns ${playType === "doubles" ? "locked teams" : "checked-in players"}. ${tournamentFormat === "double_elimination" ? "Winners advance in the winner bracket; losers drop to the loser bracket. Loser-bracket losses are eliminated." : "One loss eliminates the competitor; winners advance."} ${playType === "doubles" ? "Partners stay together, and unmatched teams receive byes within their bracket." : "Unmatched players receive byes within their bracket."}`
        : playType === "doubles"
          ? "Open play starts with random doubles teams. It has no elimination bracket: match results are recorded in the winners and losers queues, partners and opponents rotate, and the next round starts automatically when the current round is complete."
          : "Open play starts with random singles matchups. It has no elimination bracket: match results are recorded in the winners and losers queues, opponents rotate, and the next round starts automatically when the current round is complete."}</div>
      <div className="dashboard-columns">
        <section className="panel">
          <div className="panel-heading"><h3>Match generation setup</h3><span>{round > 0 ? `ROUND ${round} · ${roundComplete ? "COMPLETE" : "IN PROGRESS"}` : "ROUND 1"}</span></div>
          <div className="large-number">{availablePlayers.length}</div>
          <p className="muted">Players available for new matches</p>
          <div className="field section-gap">
            <label htmlFor="session-format">SESSION FORMAT</label>
            <select id="session-format" value={sessionFormat} disabled={!sessionFormatAvailable || round > 0 || Boolean(teamsLockedAt) || formatSaving} onChange={(event) => { const format = event.target.value; if (format === "tournament" || format === "open_play") void updateSessionFormat(format); }}>
              <option value="tournament">Tournament · winner/loser brackets</option>
              <option value="open_play">Open Play · continuous matchmaking</option>
            </select>
          </div>
          <div className="field section-gap"><label htmlFor="points-per-game">POINTS TO WIN <span className="optional-label">OPTIONAL</span></label><input id="points-per-game" type="number" min={1} max={99} value={pointsPerGame || ""} placeholder="No minimum" disabled={round > 0 || formatSaving} onChange={(event) => setPointsPerGame(event.target.value ? Math.min(99, Math.max(1, Number(event.target.value))) : 0)} onBlur={() => void updateScoringSettings(pointsPerGame, winByTwo)} /><small className="field-hint">Leave blank to end each game manually.</small></div>
          <div className="scoring-rule section-gap"><label className="checkbox-row"><input type="checkbox" checked={winByTwo} disabled={round > 0 || formatSaving} onChange={(event) => { setWinByTwo(event.target.checked); void updateScoringSettings(pointsPerGame, event.target.checked); }} /> Require a two-point lead</label><small className="field-hint">When enabled, a game can only end when one side leads by 2 points.</small></div>
          <div className="field section-gap"><label htmlFor="best-of">MATCH FORMAT</label><select id="best-of" value={bestOf} disabled={round > 0 || formatSaving} onChange={(event) => { const value = Number(event.target.value); if (value === 1 || value === 3 || value === 5) { setBestOf(value); void updateScoringSettings(pointsPerGame, winByTwo, value); } }}><option value={1}>Best of 1 game</option><option value={3}>Best of 3 games</option><option value={5}>Best of 5 games</option></select></div>
          <div className="field section-gap">
            <label htmlFor="play-type">GAME TYPE</label>
            <select id="play-type" value={playType} disabled={!playTypeAvailable || round > 0 || Boolean(teamsLockedAt) || formatSaving} onChange={(event) => { const type = event.target.value; if (type === "singles" || type === "doubles") void updatePlayType(type); }}>
              <option value="doubles">Doubles · 2 vs 2</option>
              <option value="singles">Singles · 1 vs 1</option>
            </select>
          </div>
          {round > 0 && <p className="muted">Session format and game type are locked after match generation. Start a new session to change them.</p>}
          {sessionFormat === "tournament" && <div className="field section-gap">
            <label htmlFor="tournament-format">TOURNAMENT FORMAT</label>
            <select id="tournament-format" value={tournamentFormat} disabled={round > 0 || Boolean(teamsLockedAt) || formatSaving} onChange={(event) => { const format = event.target.value; if (format === "single_elimination" || format === "double_elimination" || format === "round_robin" || format === "swiss" || format === "group_knockout") { setTournamentFormat(format); void updateTournamentFormat(format); } }}>
              <option value="double_elimination">Double elimination</option>
              <option value="single_elimination">Single elimination</option>
              <option value="round_robin">Round Robin</option>
              <option value="swiss">Swiss system</option>
              <option value="group_knockout">Group stage + knockout</option>
            </select>
          </div>}
          {sessionFormat === "tournament" && tournamentFormat === "round_robin" && <>
            <div className="field section-gap"><label htmlFor="round-robin-type">ROUND ROBIN FORMAT</label><select id="round-robin-type" value={roundRobinType} disabled={round > 0 || formatSaving} onChange={(event) => { if (event.target.value === "full" || event.target.value === "mini" || event.target.value === "double") void updateRoundRobinSettings(event.target.value); }}><option value="full">Full · every competitor once</option><option value="mini">Mini · configured matches</option><option value="double">Double · every competitor twice</option></select></div>
            {roundRobinType === "mini" && <div className="field section-gap"><label htmlFor="matches-per-competitor">MATCHES PER COMPETITOR</label><input id="matches-per-competitor" type="number" min={1} max={100} value={matchesPerCompetitor} disabled={round > 0 || formatSaving} onChange={(event) => setMatchesPerCompetitor(Math.max(1, Number(event.target.value) || 1))} onBlur={() => void updateRoundRobinSettings("mini", matchesPerCompetitor)} /></div>}
          </>}
          {sessionFormat === "tournament" && tournamentFormat === "swiss" && <>
            <div className="field section-gap"><label htmlFor="swiss-pairing">FIRST ROUND PAIRING</label><select id="swiss-pairing" value={initialPairing} disabled={round > 0 || formatSaving} onChange={(event) => { if (event.target.value === "random" || event.target.value === "seeded") void updateSwissSettings(event.target.value); }}><option value="random">Random</option><option value="seeded">Seeded by roster order</option></select></div>
            <div className="field section-gap"><label htmlFor="swiss-rounds">NUMBER OF ROUNDS</label><input id="swiss-rounds" type="number" min={1} max={30} value={numberOfRounds} disabled={round > 0 || formatSaving} onChange={(event) => setNumberOfRounds(Math.min(30, Math.max(1, Number(event.target.value) || 1)))} onBlur={() => void updateSwissSettings(initialPairing, numberOfRounds)} /></div>
            <div className="field section-gap"><label htmlFor="swiss-tiebreaker">TIEBREAKER</label><select id="swiss-tiebreaker" value={swissTiebreaker} disabled={round > 0 || formatSaving} onChange={(event) => { if (event.target.value === "buchholz" || event.target.value === "point_differential") void updateSwissSettings(initialPairing, numberOfRounds, event.target.value); }}><option value="buchholz">Buchholz (opponents' points)</option><option value="point_differential">Point differential</option></select></div>
          </>}
          {sessionFormat === "tournament" && tournamentFormat === "group_knockout" && <>
            <div className="field section-gap"><label htmlFor="number-of-groups">NUMBER OF GROUPS</label><input id="number-of-groups" type="number" min={2} max={16} value={numberOfGroups} disabled={round > 0 || formatSaving} onChange={(event) => setNumberOfGroups(Math.min(16, Math.max(2, Number(event.target.value) || 2)))} onBlur={() => void updateGroupSettings({ number_of_groups: numberOfGroups })} /></div>
            <div className="field section-gap"><label htmlFor="qualifiers-per-group">QUALIFIERS PER GROUP</label><input id="qualifiers-per-group" type="number" min={1} max={16} value={qualifiersPerGroup} disabled={round > 0 || formatSaving} onChange={(event) => setQualifiersPerGroup(Math.min(16, Math.max(1, Number(event.target.value) || 1)))} onBlur={() => void updateGroupSettings({ qualifiers_per_group: qualifiersPerGroup })} /></div>
            <div className="field section-gap"><label htmlFor="group-schedule">GROUP FIXTURES</label><select id="group-schedule" value={groupSchedule} disabled={round > 0 || formatSaving} onChange={(event) => { if (event.target.value === "full" || event.target.value === "mini") { setGroupSchedule(event.target.value); void updateGroupSettings({ group_round_robin_type: event.target.value }); } }}><option value="full">Full round robin</option><option value="mini">Mini round robin</option></select></div>
            {groupSchedule === "mini" && <div className="field section-gap"><label htmlFor="group-match-count">MATCHES PER COMPETITOR IN GROUP</label><input id="group-match-count" type="number" min={1} max={100} value={groupMatchesPerCompetitor} disabled={round > 0 || formatSaving} onChange={(event) => setGroupMatchesPerCompetitor(Math.max(1, Number(event.target.value) || 1))} onBlur={() => void updateGroupSettings({ group_matches_per_competitor: groupMatchesPerCompetitor })} /></div>}
            <div className="field section-gap"><label htmlFor="group-allocation">GROUP ASSIGNMENT</label><select id="group-allocation" value={groupAllocationMode} disabled={round > 0 || formatSaving} onChange={(event) => { if (event.target.value === "random" || event.target.value === "manual") { setGroupAllocationMode(event.target.value); void updateGroupSettings({ group_assignment_mode: event.target.value }); } }}><option value="random">Randomly distribute</option><option value="manual">Assign competitors manually</option></select></div>
            {groupAllocationMode === "manual" && <div className="section-gap"><p className="muted">Assign every checked-in {playType === "singles" ? "player" : "locked team"}. Each group needs at least two competitors.</p>{groupEntryOptions.map((entry, index) => <div className="setting-row" key={entry.key}><span>{entry.label}</span><select aria-label={`Group for ${entry.label}`} value={manualGroupAssignments[entry.key] ?? groupNames[index % groupNames.length]} disabled={round > 0 || formatSaving} onChange={(event) => setManualGroupAssignments((current) => ({ ...current, [entry.key]: event.target.value }))}>{groupNames.map((group) => <option key={group} value={group}>Group {group}</option>)}</select></div>)}<button className="button button-light section-gap" disabled={round > 0 || formatSaving || groupEntryOptions.length < numberOfGroups * 2} onClick={() => void updateGroupSettings({ group_assignment_mode: "manual", manual_group_assignments: Object.fromEntries(groupEntryOptions.map((entry, index) => [entry.key, manualGroupAssignments[entry.key] ?? groupNames[index % groupNames.length]])) })}>Save group assignments</button></div>}
          </>}
          {sessionFormat === "tournament" && ["round_robin", "swiss"].includes(tournamentFormat) && <div className="field section-gap"><label htmlFor="playoff-qualifiers">KNOCKOUT PLAYOFFS (0 = OFF)</label><input id="playoff-qualifiers" type="number" min={0} max={32} value={playoffQualifiers || ""} placeholder="No playoffs" disabled={round > 0 || formatSaving} onChange={(event) => setPlayoffQualifiers(Math.min(32, Math.max(0, Number(event.target.value) || 0)))} onBlur={() => void updatePlayoffSettings(playoffQualifiers, thirdPlaceMatch)} /></div>}
          {sessionFormat === "tournament" && ["round_robin", "swiss", "single_elimination", "group_knockout"].includes(tournamentFormat) && <label className="checkbox-row"><input type="checkbox" checked={thirdPlaceMatch} disabled={round > 0 || formatSaving} onChange={(event) => { setThirdPlaceMatch(event.target.checked); void updatePlayoffSettings(playoffQualifiers, event.target.checked); }} /> Play a third-place match after semifinals</label>}
          <div className="setting-row"><span>Assignment method</span><strong>{sessionFormat === "open_play" ? "Continuous rotation" : round ? "Winner / loser bracket" : "Random opening draw"}</strong></div>
          <button className="button button-primary full-button" onClick={generateMatches} disabled={!sessionFormatAvailable || !playTypeAvailable || formatSaving || round > 0 || availableCheckedInPlayers.length < playersPerMatch || (sessionFormat === "tournament" && playType === "doubles" && !teamsLockedAt)}>⤨ {round > 0 ? sessionFormat === "open_play" ? "Next round auto-generates" : "Opening round generated" : `Generate random ${playType} round`}</button>
        </section>
        <section className="panel">
          <div className="panel-heading"><h3>Opening draw summary</h3></div>
          <InfoRow icon="♙" title={`${availablePlayers.length} available players`} detail="Eligible for the opening draw" />
          <InfoRow icon="▤" title={`${Math.floor(availablePlayers.length / playersPerMatch)} possible matches`} detail={`Based on groups of ${playersPerMatch}`} />
          <InfoRow icon="◷" title={`${availablePlayers.length % playersPerMatch} waiting players`} detail={`Not enough players for another ${playType} match`} />
        </section>
      </div>
      {sessionFormat === "open_play" && <section className="panel section-gap"><div className="panel-heading"><h3>Manual match assignment</h3><span>{availableCheckedInPlayers.length} available players</span></div><p className="muted">Choose available players to create a match directly. Court Flow adds it to the current Open Play round and continues rotation after the results are final.</p><div className="add-player-form">{Array.from({ length: playersPerSide }, (_, index) => <div className="field" key={`manual-a-${index}`}><label htmlFor={`manual-a-${index}`}>TEAM A · PLAYER {index + 1}</label><select id={`manual-a-${index}`} value={manualMatchA[index] ?? ""} onChange={(event) => setManualMatchA((current) => { const next = [...current]; next[index] = event.target.value ? Number(event.target.value) : ""; return next; })}><option value="">Choose player</option>{availableCheckedInPlayers.filter((player) => !manualMatchA.includes(player.id) || manualMatchA[index] === player.id).map((player) => <option key={player.id} value={player.id}>{player.name}</option>)}</select></div>)}{Array.from({ length: playersPerSide }, (_, index) => <div className="field" key={`manual-b-${index}`}><label htmlFor={`manual-b-${index}`}>TEAM B · PLAYER {index + 1}</label><select id={`manual-b-${index}`} value={manualMatchB[index] ?? ""} onChange={(event) => setManualMatchB((current) => { const next = [...current]; next[index] = event.target.value ? Number(event.target.value) : ""; return next; })}><option value="">Choose player</option>{availableCheckedInPlayers.filter((player) => !manualMatchA.includes(player.id) && (!manualMatchB.includes(player.id) || manualMatchB[index] === player.id)).map((player) => <option key={player.id} value={player.id}>{player.name}</option>)}</select></div>)}<button className="button button-light" onClick={createManualMatch} disabled={availableCheckedInPlayers.length < playersPerMatch || [...manualMatchA, ...manualMatchB].filter(Boolean).length !== playersPerMatch}>Assign manual match</button></div></section>}
      <section className="panel section-gap"><div className="panel-heading"><h3>Current matchups</h3><span>{activeMatches.length} active</span></div>{activeMatches.length ? activeMatches.map(matchCard) : <Empty>No matchups generated yet.</Empty>}</section>
    </>;

    if (page === "games") return <>
      {heading("COURT OPERATIONS", "Game management", `Monitor ${playType} match status and record match outcomes.`)}
      <div className="notice">Use +1 to add a point or −1 to correct a scoring mistake. Select End game when play is finished. {pointsPerGame ? `The winner must reach ${pointsPerGame} points` : "A winner must have a higher score"}{winByTwo ? " and lead by two" : ""}. There is no game timer.</div>
      <div className="stats-grid">{stat("ONGOING", ongoingMatches.length, "Currently playing", "▣")}{stat("QUEUED", queuedMatches.length, "Waiting to start", "◷")}{stat("COMPLETED", completedMatches.length, "Finished matches", "✓")}{stat("AVAILABLE PLAYERS", availablePlayers.length, "Not assigned", "♙")}</div>
      <section className="panel"><div className="panel-heading"><h3>Match board</h3><span>{matches.length} total matches</span></div>{matches.length ? matches.map(matchCard) : <Empty>No games yet. Generate matches to populate the board.</Empty>}</section>
    </>;

    if (page === "queues" && sessionFormat === "tournament" && tournamentFormat === "group_knockout" && groupStageActive) return <>
      {heading("GROUP STAGE", "Group fixtures", "Competitors play within their assigned groups. Qualifiers advance automatically when all group results are final.")}
      <section className="panel"><div className="panel-heading"><h3>Group matches</h3><span>{matches.filter((match) => match.bracket === "Group").length} fixtures</span></div>{matches.filter((match) => match.bracket === "Group").length ? matches.filter((match) => match.bracket === "Group").map(matchCard) : <Empty>Group fixtures will appear here.</Empty>}</section>
      <section className="panel section-gap"><div className="panel-heading"><h3>Group standings</h3><button className="button button-light button-small" onClick={() => setPage("standings")}>View standings →</button></div>{standings.length ? <p className="muted">{standings.map((entry) => `${entry.group ?? "Group"} #${entry.group_rank}: ${entry.name}`).join(" · ")}</p> : <Empty>Group standings update as results are recorded.</Empty>}</section>
    </>;

    if (page === "queues" && sessionFormat === "tournament" && tournamentFormat === "round_robin" && bracketStage !== "playoff") return <>
      {heading("ROUND ROBIN", "Fixtures", "All Round Robin matches are scheduled up front. Use Standings to review rankings.")}
      <section className="panel"><div className="panel-heading"><h3>Scheduled matches</h3><span>{matches.length} fixtures</span></div>{matches.length ? matches.map(matchCard) : <Empty>Generate the tournament fixtures to get started.</Empty>}<button className="button button-light section-gap" onClick={() => setPage("standings")}>View standings →</button></section>
    </>;

    if (page === "queues" && sessionFormat === "tournament" && tournamentFormat === "swiss" && bracketStage !== "playoff") return <>
      {heading("SWISS SYSTEM", "Round fixtures", `Round ${round} of ${numberOfRounds}. Pairings follow current standings and avoid rematches when possible.`)}
      <section className="panel"><div className="panel-heading"><h3>Current round</h3><span>{currentRoundMatches.length} matches · {roundComplete ? "complete" : "in progress"}</span></div>{currentRoundMatches.length ? currentRoundMatches.map(matchCard) : <Empty>Generate the first Swiss round to begin.</Empty>}</section>
      <section className="panel section-gap"><div className="panel-heading"><h3>Standings and bye history</h3><button className="button button-light button-small" onClick={() => setPage("standings")}>View standings →</button></div>{standings.length ? <p className="muted">{standings.filter((entry) => entry.byes > 0).map((entry) => `${entry.name}: ${entry.byes} bye(s)`).join(" · ") || "No byes have been assigned."}</p> : <Empty>Standings appear after results are recorded.</Empty>}</section>
    </>;

    if (page === "queues") return <>
      {heading(sessionFormat === "open_play" && playType === "doubles" ? "RANDOM PARTNER ROTATION" : sessionFormat === "open_play" ? "CONTINUOUS OPEN PLAY" : tournamentFormat === "single_elimination" ? "SINGLE-ELIMINATION BRACKET" : tournamentFormat === "group_knockout" ? "GROUP KNOCKOUT" : "DOUBLE-ELIMINATION BRACKET", "Winner & loser queues", sessionFormat === "open_play" ? "Recent winners and losers are shown for rotation; no one is eliminated." : `Track ${bracketEntryLabel} from the ${tournamentFormat === "group_knockout" ? "group stage" : "opening draw"} through the championship final.`)}
      {sessionFormat === "tournament" && tournamentComplete && championTeam && <div className="notice"><strong>Champion crowned!</strong> {championTeam.join(" and ")} {championTeam.length === 1 ? "wins" : "win"} the tournament.</div>}
      {openPlayChampion && openPlayChampion.length > 0 && <div className="notice"><strong>Open Play champion:</strong> {openPlayChampion.join(" and ")}. Champion is determined when the session closes, using wins, head-to-head results, point differential, and points scored.</div>}
      {sessionFormat === "tournament" && activeResetFinalMatch && !tournamentComplete && <div className="notice">The loser-bracket side won the grand final. Play the reset final to decide the champion.</div>}
      <div className="notice">{sessionFormat === "open_play"
        ? "Open Play is continuous and has no elimination bracket. Winners and losers are tracked for the most recent round, players rotate to reduce repeat matchups, and the next round is created automatically when all current matches are completed. When the session closes, the leaderboard determines the champion by wins, head-to-head results, point differential, then points scored."
        : tournamentFormat === "single_elimination"
          ? `One loss eliminates a ${playType === "singles" ? "player" : "team"}. Winners advance in the same bracket; unmatched ${playType === "singles" ? "players" : "teams"} receive byes. The final match decides the champion.`
          : tournamentFormat === "group_knockout"
            ? `Competitors play in ${numberOfGroups} groups. The top ${qualifiersPerGroup} from each group advance to a single-elimination knockout. The knockout final decides the champion.`
          : playType === "doubles"
          ? "After the random opening round, winner-bracket teams that lose drop into the loser bracket. Loser-bracket teams that lose are eliminated. Winners advance within their bracket, and unpaired teams receive byes. The two bracket champions meet in the grand final; if the loser-bracket champion wins, a reset final is played."
          : "Players who win advance in the winner bracket; players who lose drop to the loser bracket. A second loss eliminates a player. Unpaired players receive byes, and the two bracket finalists meet in the grand final; if the loser-bracket player wins, a reset final is played."}</div>
      {sessionFormat === "tournament" && tournamentFormat !== "group_knockout" && <div className="notice">{tournamentFormat === "double_elimination" ? "Winner and loser brackets stay separate." : "Competitors stay in the single-elimination bracket."} If a bracket has an odd number of {playType === "singles" ? "players" : "teams"}, its unmatched {playType === "singles" ? "player" : "team"} gets a bye: no match or win/loss is recorded, and they wait in that same bracket for a pairing.</div>}
      <div className="dashboard-columns">
        <section className="panel"><div className="panel-heading"><h3>🏆 Winner queue</h3><span>{winnerQueue.length} players · {winnerTeams.length} {playType === "singles" ? "entries" : "teams"}</span></div>{winnerTeams.length ? winnerTeams.flatMap((team, teamIndex) => team.map((p, playerIndex) => <InfoRow key={`${teamIndex}-${p}`} icon={playerIndex ? "↳" : String(teamIndex + 1)} title={p} detail={waitingWinnerTeams.includes(team) ? "Bye · no match result; waiting in this bracket" : `Winner · round ${round}`} />)) : <Empty>{`Winning ${bracketEntryLabel} appear here after round results are recorded.`}</Empty>}</section>
        {tournamentFormat === "double_elimination" && <section className="panel"><div className="panel-heading"><h3>↻ Loser queue</h3><span>{loserQueue.length} players · {loserTeams.length} {playType === "singles" ? "entries" : "teams"}</span></div>{loserTeams.length ? loserTeams.flatMap((team, teamIndex) => team.map((p, playerIndex) => <InfoRow key={`${teamIndex}-${p}`} icon={playerIndex ? "↳" : String(teamIndex + 1)} title={p} detail={waitingLoserTeams.includes(team) ? "Bye · no match result; waiting in this bracket" : `Loser · round ${round}`} />)) : <Empty>Losing players appear here after match results are recorded.</Empty>}</section>}
      </div>
      {sessionFormat === "open_play"
        ? <section className="panel section-gap"><div className="panel-heading"><h3>{openPlayChampion ? "Open Play champion" : "Continuous next round"}</h3><span>{openPlayChampion ? "Session complete" : queuedMatches.length ? `${queuedMatches.length} queued` : "Waiting for current games"}</span></div><p className="muted">{openPlayChampion ? `${openPlayChampion.join(" and ")} ${openPlayChampion.length === 1 ? "is" : "are"} the session champion based on the final standings. The ranking uses wins, head-to-head results, point differential, then points scored.` : "After every match in the current round is completed, Court Flow automatically draws the next round. Players who have played fewer games are prioritized when the player count leaves anyone waiting."}</p></section>
        : <section className="panel section-gap"><div className="panel-heading"><h3>{grandFinalReady ? "Grand final" : singleEliminationFinalReady ? "Tournament final" : activeResetFinalMatch && !tournamentComplete ? "Grand final reset" : tournamentComplete ? "Champion crowned" : "Next bracket round"}</h3><span>{tournamentComplete ? "Champion decided" : roundComplete ? "Current round complete" : "Waiting for results"}</span></div><p className="muted">{grandFinalReady ? `The winner-bracket ${playType === "singles" ? "player" : "team"} plays the loser-bracket ${playType === "singles" ? "player" : "team"}. If the loser-bracket side wins, a reset final will decide the champion.` : singleEliminationFinalReady ? "The remaining two winners meet in the final; its winner is champion." : activeResetFinalMatch && !tournamentComplete ? "Play the reset final. Its winner is the champion." : tournamentComplete ? "The final has been completed." : playType === "singles" ? "Players advance based on match results; unpaired players receive byes." : "Winner-bracket winners advance; their opponents drop to the loser bracket. In the loser bracket, winners advance and losers are eliminated. Teams keep their partners, and unpaired teams receive byes."}</p>{roundComplete && !tournamentComplete ? <p className="muted">The next bracket matches are generated automatically after the last result is finalized.</p> : null}</section>}
    </>;

    if (page === "standings") return <>
      {heading(sessionFormat === "open_play" ? "OPEN PLAY RESULTS" : "TOURNAMENT RESULTS", "Standings", sessionFormat === "open_play" ? "Track each player's results across rotating matches. The final ranking determines the champion when the session closes." : tournamentFormat === "round_robin" ? "Rankings update as Round Robin match results are recorded." : tournamentFormat === "swiss" ? `Swiss rankings update after each round. Tiebreaker: ${swissTiebreaker === "buchholz" ? "Buchholz opponent strength" : "point differential"}.` : tournamentFormat === "group_knockout" ? "Group rankings determine who advances to the knockout stage." : "Standings are available for Round Robin, Swiss, and group tournaments.")}
      {sessionFormat === "open_play" || tournamentFormat === "round_robin" || tournamentFormat === "swiss" || tournamentFormat === "group_knockout" ? <section className="panel"><div className="panel-heading"><h3>{sessionFormat === "open_play" ? "Open Play leaderboard" : tournamentFormat === "swiss" ? "Swiss System" : tournamentFormat === "group_knockout" ? "Group Stage" : roundRobinType === "double" ? "Double Round Robin" : roundRobinType === "mini" ? "Mini Round Robin" : "Full Round Robin"}</h3><span>{standings.length} competitors</span></div>
        {sessionFormat === "open_play" && <p className="muted section-gap">The champion is crowned when the session closes. Rankings use wins, head-to-head results, point differential, then points scored.</p>}
        {standings.length ? <div className="table-wrap"><table><thead><tr>{tournamentFormat === "group_knockout" && sessionFormat === "tournament" && <><th>GROUP</th><th>GROUP RANK</th></>}<th>RANK</th><th>COMPETITOR</th><th>PLAYED</th><th>WINS</th><th>LOSSES</th>{tournamentFormat === "swiss" && sessionFormat === "tournament" && <><th>BYE</th><th>TP</th><th>BUCHHOLZ</th></>}{!(sessionFormat === "tournament" && tournamentFormat === "group_knockout") && <th>WIN %</th>}<th>POINTS FOR</th><th>POINTS AGAINST</th><th>DIFFERENTIAL</th><th>HEAD TO HEAD</th></tr></thead><tbody>{standings.map((entry) => <tr key={entry.competitor_id}>{tournamentFormat === "group_knockout" && sessionFormat === "tournament" && <><td>{entry.group}</td><td>{entry.group_rank}</td></>}<td>{entry.rank}</td><td><strong>{entry.name}</strong></td><td>{entry.matches_played}</td><td>{entry.wins}</td><td>{entry.losses}</td>{tournamentFormat === "swiss" && sessionFormat === "tournament" && <><td>{entry.byes}</td><td>{entry.tournament_points}</td><td>{entry.buchholz_score}</td></>}{!(sessionFormat === "tournament" && tournamentFormat === "group_knockout") && <td>{entry.win_percentage}%</td>}<td>{entry.points_for}</td><td>{entry.points_against}</td><td>{entry.point_differential > 0 ? `+${entry.point_differential}` : entry.point_differential}</td><td>{entry.head_to_head_score}</td></tr>)}</tbody></table></div> : <Empty>Standings will appear after match results are recorded.</Empty>}
      </section> : <div className="notice">Choose Round Robin or Swiss as the tournament format to view standings.</div>}
    </>;

    if (page === "reports") return <>
      {heading("SESSION REPORTS", "Reports & exports", "Create reports from the saved registration, match, and standings records.")}
      <section className="panel"><div className="panel-heading"><h3>Choose a report</h3><span>{reportRows.length} rows</span></div>
        <div className="setting-row"><div className="field"><label htmlFor="report-type">REPORT TYPE</label><select id="report-type" value={reportType} onChange={(event) => setReportType(event.target.value as typeof reportType)}><option value="summary">Tournament summary</option><option value="registration">Player registration</option><option value="attendance">Attendance</option><option value="teams">Team formation</option><option value="matches">Match schedule and results</option><option value="brackets">Tournament brackets</option><option value="standings">Standings and rankings</option><option value="player_statistics">Player statistics</option><option value="team_statistics">Team statistics</option><option value="court_utilization">Court utilization</option><option value="champions">Champion and runner-up</option></select></div><div className="quick-actions"><button className="button button-light" onClick={exportReportCsv} disabled={reportBusy || reportRows.length === 0}>Download Excel CSV</button><button className="button button-primary" onClick={printReportPdf} disabled={reportBusy || reportRows.length === 0}>Print / Save as PDF</button></div></div>
        {reportBusy ? <Empty>Loading saved report data…</Empty> : reportRows.length ? <div className="table-wrap section-gap"><table><thead><tr>{Object.keys(reportRows[0]).map((column) => <th key={column}>{column.replaceAll("_", " ")}</th>)}</tr></thead><tbody>{reportRows.map((row, index) => <tr key={index}>{Object.keys(reportRows[0]).map((column) => <td key={column}>{row[column] ?? "—"}</td>)}</tr>)}</tbody></table></div> : <Empty>No report rows are available for this session yet.</Empty>}
      </section>
    </>;

    if (page === "audit") return <>
      {heading("SESSION HISTORY", "Organizer activity", "Review recorded session, team, match, and court management actions.")}
      <section className="panel"><div className="panel-heading"><h3>Audit log</h3><span>{auditEvents.length} events · latest first</span></div>{auditEvents.length ? <div className="table-wrap"><table><thead><tr><th>WHEN</th><th>ORGANIZER</th><th>ACTION</th><th>RECORD</th><th>DETAILS</th></tr></thead><tbody>{auditEvents.map((event) => <tr key={event.id}><td>{new Date(event.created_at).toLocaleString()}</td><td>{event.user_name ?? "System"}</td><td>{event.action.replaceAll("_", " ")}</td><td>{event.entity_type ? `${event.entity_type}${event.entity_id ? ` #${event.entity_id}` : ""}` : "—"}</td><td><code>{JSON.stringify(event.details)}</code></td></tr>)}</tbody></table></div> : <Empty>Organizer actions will be recorded here.</Empty>}</section>
    </>;

    if (page === "history") return <>
      {heading("SESSION RECORDS", "Match history", "Review completed matches and their recorded outcomes.")}
      <section className="panel"><div className="panel-heading"><h3>Completed matches</h3><span>{completedMatches.length} records</span></div>
        {completedMatches.length ? <div className="table-wrap"><table><thead><tr><th>MATCH</th><th>ROUND</th><th>BRACKET</th><th>{playType === "singles" ? "PLAYER A" : "TEAM A"}</th><th>{playType === "singles" ? "PLAYER B" : "TEAM B"}</th><th>FINAL SCORE</th><th>WINNER</th><th>RESULT TYPE</th><th>ELAPSED</th><th>FINISHED</th>{canCorrectResults && <th>ACTION</th>}</tr></thead><tbody>{completedMatches.map((m) => <Fragment key={m.id}><tr><td>#{m.displayNumber}</td><td>{m.round}</td><td>{m.bracket ?? "Opening"}</td><td>{m.a.join(" + ")}</td><td>{m.b.join(" + ")}</td><td>{m.scoreA}–{m.scoreB}</td><td><span className="pill completed">{m.winner === "Team A" ? `${sideLabel} A` : `${sideLabel} B`}</span></td><td>{m.completionType ?? "normal"}{m.resultNote ? ` · ${m.resultNote}` : ""}</td><td>{formatDuration(m.durationSeconds)}</td><td>{formatFinishedAt(m.completedAt)}</td>{canCorrectResults && <td><button className="text-button" onClick={() => { setCorrectingMatchId(correctingMatchId === m.id ? null : m.id); setCorrectedScoreA(m.scoreA); setCorrectedScoreB(m.scoreB); setCorrectionNote(""); }}>Correct result</button></td>}</tr>{correctingMatchId === m.id && canCorrectResults && <tr><td colSpan={11}><div className="add-player-form"><div className="field"><label>PLAYER / TEAM A SCORE</label><input type="number" min={0} max={500} value={correctedScoreA} onChange={(event) => setCorrectedScoreA(Number(event.target.value))} /></div><div className="field"><label>PLAYER / TEAM B SCORE</label><input type="number" min={0} max={500} value={correctedScoreB} onChange={(event) => setCorrectedScoreB(Number(event.target.value))} /></div><div className="field"><label>CORRECTION REASON</label><input value={correctionNote} onChange={(event) => setCorrectionNote(event.target.value)} maxLength={255} placeholder="Why is this result being corrected?" /></div><button className="button button-primary" onClick={() => void saveCorrectedResult(m.id)} disabled={!correctionNote.trim() || correctedScoreA === correctedScoreB}>Save correction</button></div></td></tr>}</Fragment>)}</tbody></table></div> : <Empty>No completed matches to display yet.</Empty>}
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
  }, [page, players, matches, round, newPlayer, search, notice, now, sessionName, sessionFormat, playType, playTypeAvailable, playersPerMatch, sideLabel, bracketEntryLabel, formatSaving, publicToken, tenantId, sessionId, tenants, reportType, reportRows, reportBusy, auditEvents, tournamentFormat, roundRobinType, matchesPerCompetitor, numberOfRounds, initialPairing, swissTiebreaker, numberOfGroups, qualifiersPerGroup, groupSchedule, groupMatchesPerCompetitor, groupAllocationMode, manualGroupAssignments, playoffQualifiers, thirdPlaceMatch, bracketStage, standings, teamsLockedAt, sessionTeams, teamAssignmentMode, manualPlayerA, manualPlayerB, teamBusy, editingTeamId, editingPlayerA, editingPlayerB, manualMatchA, manualMatchB, pointsPerGame, winByTwo, bestOf, canCorrectResults, correctingMatchId, correctedScoreA, correctedScoreB, correctionNote, courts, newCourtName]);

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
