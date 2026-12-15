"use client";

import { useEffect, useState } from "react";
import { apiRequest } from "../../lib/api";

type PublicMatch = {
  id: number;
  match_number: number;
  round: number;
  bracket: "winner" | "loser" | "final" | "reset" | "group" | "third_place" | null;
  team_a: string[];
  team_b: string[];
  status: "queued" | "ongoing" | "completed";
  score_a: number;
  score_b: number;
  games_won_a: number;
  games_won_b: number;
  game_scores: string[];
  winner: "team_a" | "team_b" | null;
  started_at: string | null;
  completed_at: string | null;
  court: string | null;
  scheduled_at: string | null;
};
type DisplayData = {
  session: { id: number; name: string; status: "active" | "completed"; format: "tournament" | "open_play"; play_type?: "singles" | "doubles"; tournament_format?: "single_elimination" | "double_elimination" | "round_robin" | "swiss" | "group_knockout" };
  tenant: { name: string; slug: string };
  ongoing_matches: PublicMatch[];
  queued_matches: PublicMatch[];
  last_result: PublicMatch | null;
  tournament_complete: boolean;
  champion: string[] | null;
};

function elapsed(startedAt: string, now: number) {
  const seconds = Math.max(0, Math.floor((now - new Date(startedAt).getTime()) / 1000));
  const minutes = Math.floor(seconds / 60);
  return `${String(minutes).padStart(2, "0")}:${String(seconds % 60).padStart(2, "0")}`;
}

function bracketLabel(match: PublicMatch, tournamentFormat?: string) {
  if (match.bracket === "final") return tournamentFormat === "single_elimination" ? " · FINAL" : " · GRAND FINAL";
  if (match.bracket === "reset") return " · GRAND FINAL RESET";
  return "";
}

export default function PublicCourtDisplay({ token }: { token: string }) {
  const [data, setData] = useState<DisplayData | null>(null);
  const [error, setError] = useState("");
  const [now, setNow] = useState(() => Date.now());

  useEffect(() => {
    let cancelled = false;
    const refresh = async () => {
      try {
        const result = await apiRequest<DisplayData>(`public/sessions/${encodeURIComponent(token)}`);
        if (!cancelled) {
          setData(result);
          setError("");
        }
      } catch (reason) {
        if (!cancelled) setError(reason instanceof Error ? reason.message : "Could not load live display.");
      }
    };
    void refresh();
    const refreshId = window.setInterval(() => { void refresh(); }, 4000);
    const clockId = window.setInterval(() => setNow(Date.now()), 1000);
    return () => {
      cancelled = true;
      window.clearInterval(refreshId);
      window.clearInterval(clockId);
    };
  }, [token]);

  if (!data) return <main className="public-display-shell"><section className="live-board"><h1>{error || "Loading live court…"}</h1></section></main>;
  const sideLabel = data.session.play_type === "singles" ? "Player" : "Team";

  return <main className="public-display-shell">
    <section className="live-board">
      <header className="live-header">
        <div><div className="live-eyebrow">{data.tenant.name}</div><h2>COURT FLOW <span>●</span></h2><p>{data.session.name} · {data.session.play_type === "singles" ? "Singles" : "Doubles"} · {data.session.format === "tournament" ? "Tournament" : "Open Play"} · {data.session.status === "completed" ? "Session results" : "Live court display"}</p></div>
        <span className={`live-badge${data.session.status === "completed" ? " closed" : ""}`}>{data.session.status === "completed" ? "SESSION CLOSED" : "● LIVE"}</span>
      </header>
      <div className="live-columns">
        <div className="live-box"><h3>NOW PLAYING</h3>
          {data.ongoing_matches.length ? data.ongoing_matches.map((match) => <div className="live-match" key={match.id}>
            <small>MATCH {match.match_number} · ROUND {match.round}{bracketLabel(match, data.session.tournament_format)}</small>
            {match.court && <small>{match.court}{match.scheduled_at ? ` · ${new Date(match.scheduled_at).toLocaleString()}` : ""}</small>}
            <strong>{match.team_a.join(" + ")}</strong><span>VS</span><strong>{match.team_b.join(" + ")}</strong>
            <strong className="live-score">{match.score_a} — {match.score_b}</strong>
            {match.game_scores.length > 0 && <small>SERIES {match.games_won_a}–{match.games_won_b} · GAMES {match.game_scores.join(", ")}</small>}
            {match.started_at && <strong className="live-elapsed">PLAYING FOR · {elapsed(match.started_at, now)}</strong>}
          </div>) : <p className="live-empty">No ongoing matches. Check back shortly.</p>}
        </div>
        <div className="live-box"><h3>UP NEXT</h3>
          {data.queued_matches.length ? data.queued_matches.map((match) => <div className="live-match" key={match.id}>
            <small>MATCH {match.match_number} · ROUND {match.round}{bracketLabel(match, data.session.tournament_format)}</small>
            {match.court && <small>{match.court}{match.scheduled_at ? ` · ${new Date(match.scheduled_at).toLocaleString()}` : ""}</small>}
            <strong>{match.team_a.join(" + ")}</strong><span>VS</span><strong>{match.team_b.join(" + ")}</strong>
          </div>) : <p className="live-empty">No upcoming matches in queue.</p>}
        </div>
      </div>
      {data.tournament_complete && data.champion && <div className="live-champion">
        <span>TOURNAMENT COMPLETE</span>
        <strong>🏆 {data.champion.join(" + ")}</strong>
        <small>CHAMPION{data.champion.length > 1 ? "S" : ""}</small>
      </div>}
      {data.last_result && <div className="live-result">
        <div className="live-result-heading">LAST RESULT · MATCH {data.last_result.match_number}{bracketLabel(data.last_result, data.session.tournament_format)}</div>
        <div className="live-result-teams">
          <div className={data.last_result.winner === "team_a" ? "live-result-winner" : ""}><strong>{data.last_result.team_a.join(" + ")}</strong><span>{sideLabel} A · {data.last_result.score_a}</span></div>
          <b>—</b>
          <div className={data.last_result.winner === "team_b" ? "live-result-winner" : ""}><strong>{data.last_result.team_b.join(" + ")}</strong><span>{sideLabel} B · {data.last_result.score_b}</span></div>
        </div>
        <p>Winner: <strong>{data.last_result.winner === "team_a" ? data.last_result.team_a.join(" + ") : data.last_result.team_b.join(" + ")}</strong></p>
      </div>}
      <footer className="live-footer"><span>PLAY FAIR. PLAY MORE.</span><span>{data.tenant.name.toUpperCase()} · AUTO-REFRESHING</span></footer>
    </section>
  </main>;
}
