"use client";

import { useEffect, useRef } from "react";

const YOUTUBE_API_SRC = "https://www.youtube.com/iframe_api";
const VIMEO_ORIGIN = "https://player.vimeo.com";
const VIDEO_IFRAME_ALLOW =
  "accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture";

export type EmbedProvider = "youtube" | "vimeo" | "unknown";

/** Returns the player that serves an embed URL produced by `lessonVideoEmbed`. */
export function embedProvider(src: string): EmbedProvider {
  try {
    const host = new URL(src).hostname.replace(/^www\./, "");
    if (host === "youtube.com" || host === "youtube-nocookie.com") {
      return "youtube";
    }
    if (host === "player.vimeo.com") {
      return "vimeo";
    }
  } catch {
    return "unknown";
  }
  return "unknown";
}

/** Extracts the video id from a `https://www.youtube.com/embed/{id}` URL. */
export function youtubeVideoId(src: string): string {
  try {
    return new URL(src).pathname.split("/").filter(Boolean).pop() ?? "";
  } catch {
    return "";
  }
}

/** True when a Vimeo player.js message reports that playback reached the end. */
export function isVimeoFinishMessage(data: unknown): boolean {
  const payload = parseMessage(data);
  return typeof payload === "object" && payload !== null && "event" in payload
    ? payload.event === "finish"
    : false;
}

function parseMessage(data: unknown): unknown {
  if (typeof data !== "string") {
    return data;
  }
  try {
    return JSON.parse(data) as unknown;
  } catch {
    return null;
  }
}

type YouTubeStateChangeEvent = { data: number };

type YouTubePlayer = { destroy: () => void };

type YouTubeNamespace = {
  Player: new (
    element: HTMLElement,
    options: {
      videoId: string;
      playerVars?: Record<string, number>;
      events?: {
        onReady?: () => void;
        onStateChange?: (event: YouTubeStateChangeEvent) => void;
      };
    },
  ) => YouTubePlayer;
  PlayerState: { ENDED: number };
};

declare global {
  interface Window {
    YT?: YouTubeNamespace;
    onYouTubeIframeAPIReady?: () => void;
  }
}

let youtubeApiLoading: Promise<void> | null = null;

function loadYouTubeApi(): Promise<void> {
  if (window.YT?.Player) {
    return Promise.resolve();
  }
  youtubeApiLoading ??= new Promise<void>((resolve, reject) => {
    const previousReady = window.onYouTubeIframeAPIReady;
    window.onYouTubeIframeAPIReady = () => {
      previousReady?.();
      resolve();
    };
    const script = document.createElement("script");
    script.src = YOUTUBE_API_SRC;
    script.async = true;
    script.onerror = () => {
      youtubeApiLoading = null;
      reject(new Error("YouTube player failed to load"));
    };
    document.head.appendChild(script);
  });
  return youtubeApiLoading;
}

type LessonEmbedPlayerProps = {
  src: string;
  title: string;
  onLoad?: () => void;
  onEnded: () => void;
};

/**
 * YouTube and Vimeo player that reports when playback reaches the end.
 * Embeds do not expose watch time to the page, so completion relies on the end event only.
 */
export function LessonEmbedPlayer({ src, title, onLoad, onEnded }: LessonEmbedPlayerProps) {
  const provider = embedProvider(src);
  const callbacksRef = useRef({ onLoad, onEnded });
  const youtubeHostRef = useRef<HTMLDivElement | null>(null);
  const vimeoFrameRef = useRef<HTMLIFrameElement | null>(null);

  useEffect(() => {
    callbacksRef.current = { onLoad, onEnded };
  }, [onLoad, onEnded]);

  useEffect(() => {
    const host = youtubeHostRef.current;
    const videoId = youtubeVideoId(src);
    if (provider !== "youtube" || !host || videoId === "") {
      return;
    }
    let player: YouTubePlayer | null = null;
    let cancelled = false;
    loadYouTubeApi()
      .then(() => {
        if (cancelled || !window.YT) {
          return;
        }
        player = new window.YT.Player(host, {
          videoId,
          playerVars: { playsinline: 1, rel: 0 },
          events: {
            onReady: () => callbacksRef.current.onLoad?.(),
            onStateChange: (event) => {
              if (window.YT && event.data === window.YT.PlayerState.ENDED) {
                callbacksRef.current.onEnded();
              }
            },
          },
        });
      })
      .catch(() => {
        // Without the API the learner cannot complete this lesson; the warning stays visible.
      });
    return () => {
      cancelled = true;
      player?.destroy();
    };
  }, [provider, src]);

  useEffect(() => {
    if (provider !== "vimeo") {
      return;
    }
    function onMessage(event: MessageEvent) {
      if (event.origin !== VIMEO_ORIGIN) {
        return;
      }
      if (event.source !== vimeoFrameRef.current?.contentWindow) {
        return;
      }
      if (isVimeoFinishMessage(event.data)) {
        callbacksRef.current.onEnded();
      }
    }
    window.addEventListener("message", onMessage);
    return () => window.removeEventListener("message", onMessage);
  }, [provider]);

  if (provider === "youtube") {
    return <div ref={youtubeHostRef} aria-label={title} className="h-full w-full" />;
  }

  if (provider === "vimeo") {
    const vimeoSrc = new URL(src);
    vimeoSrc.searchParams.set("api", "1");
    return (
      <iframe
        ref={vimeoFrameRef}
        title={title}
        src={vimeoSrc.toString()}
        className="h-full w-full"
        allow={VIDEO_IFRAME_ALLOW}
        allowFullScreen
        onLoad={() => {
          vimeoFrameRef.current?.contentWindow?.postMessage(
            JSON.stringify({ method: "addEventListener", value: "finish" }),
            VIMEO_ORIGIN,
          );
          callbacksRef.current.onLoad?.();
        }}
      />
    );
  }

  return null;
}
