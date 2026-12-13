import PublicCourtDisplay from "./public-court-display";

export default async function DisplayPage({ params }: { params: Promise<{ token: string }> }) {
  const { token } = await params;
  return <PublicCourtDisplay token={token} />;
}
