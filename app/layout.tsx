import type { Metadata } from "next";
import "./globals.css";

export const metadata: Metadata = {
  title: "Court Flow | Pickleball Management",
  description: "Manage pickleball workspaces, sessions, brackets, live scores, and court displays.",
};

export default function RootLayout({ children }: Readonly<{ children: React.ReactNode }>) {
  return (
    <html lang="en">
      <body>{children}</body>
    </html>
  );
}
