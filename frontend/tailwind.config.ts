import type { Config } from "tailwindcss";

const config: Config = {
  darkMode: "class",
  content: [
    "./index.html",
    "./src/**/*.{js,ts,jsx,tsx,mdx}",
  ],
  theme: {
    extend: {
      colors: {
        // The stock shades that pages name directly, tuned to one family. The 600s
        // and 700s are text on white, so each passes 4.5:1; the stock emerald,
        // amber and orange 600 do not. Indigo, blue, violet and purple all land
        // on the brand colour.
        emerald: { 500: "#178561", 600: "#0b7350", 700: "#085d41" },
        green: { 500: "#178561", 600: "#0b7350", 700: "#085d41" },
        red: { 500: "#cf4539", 600: "#b83227", 700: "#9a271e" },
        rose: { 600: "#b83227", 700: "#9a271e" },
        amber: { 500: "#b47408", 600: "#8f5b00", 700: "#784b00" },
        yellow: { 700: "#784b00" },
        orange: { 500: "#b85c14", 600: "#a14c0b", 700: "#873f08" },
        blue: { 500: "#5a52dc", 600: "#463ed0", 700: "#3a33b3" },
        indigo: { 500: "#5a52dc", 600: "#463ed0", 700: "#3a33b3" },
        violet: { 600: "#463ed0", 700: "#3a33b3" },
        purple: { 500: "#5a52dc", 600: "#463ed0", 700: "#3a33b3" },
        pink: { 600: "#3a33b3" },
        gray: {
          50: "#f8f8fa", 100: "#f1f1f4", 200: "#e1e1e7", 300: "#cbcbd3", 400: "#92929f",
          500: "#696977", 600: "#53535f", 700: "#3f3f4a", 800: "#2a2a34", 900: "#1a1a29",
        },
        canvas: "hsl(var(--canvas))",
        border: "hsl(var(--border))",
        input: "hsl(var(--input))",
        ring: "hsl(var(--ring))",
        background: "hsl(var(--background))",
        foreground: "hsl(var(--foreground))",
        primary: {
          DEFAULT: "hsl(var(--primary))",
          foreground: "hsl(var(--primary-foreground))",
        },
        secondary: {
          DEFAULT: "hsl(var(--secondary))",
          foreground: "hsl(var(--secondary-foreground))",
        },
        destructive: {
          DEFAULT: "hsl(var(--destructive))",
          foreground: "hsl(var(--destructive-foreground))",
        },
        muted: {
          DEFAULT: "hsl(var(--muted))",
          foreground: "hsl(var(--muted-foreground))",
        },
        accent: {
          DEFAULT: "hsl(var(--accent))",
          foreground: "hsl(var(--accent-foreground))",
        },
        card: {
          DEFAULT: "hsl(var(--card))",
          foreground: "hsl(var(--card-foreground))",
        },
        popover: {
          DEFAULT: "hsl(var(--popover))",
          foreground: "hsl(var(--popover-foreground))",
        },
      },
      borderRadius: {
        lg: "var(--radius)",
        md: "calc(var(--radius) - 2px)",
        sm: "calc(var(--radius) - 4px)",
      },
    },
  },
  plugins: [],
};
export default config;
