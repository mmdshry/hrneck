import { describe, expect, it } from "vitest";
import {
  embedProvider,
  isVimeoFinishMessage,
  youtubeVideoId,
} from "./lesson-embed-player";

describe("embedProvider", () => {
  it("recognises YouTube and Vimeo embed URLs", () => {
    expect(embedProvider("https://www.youtube.com/embed/dQw4w9WgXcQ")).toBe("youtube");
    expect(embedProvider("https://player.vimeo.com/video/123")).toBe("vimeo");
  });

  it("treats other hosts and invalid URLs as unknown", () => {
    expect(embedProvider("https://example.com/clip.mp4")).toBe("unknown");
    expect(embedProvider("not a url")).toBe("unknown");
  });
});

describe("youtubeVideoId", () => {
  it("reads the id from an embed URL", () => {
    expect(youtubeVideoId("https://www.youtube.com/embed/dQw4w9WgXcQ")).toBe("dQw4w9WgXcQ");
  });
});

describe("isVimeoFinishMessage", () => {
  it("accepts finish events sent as JSON strings or objects", () => {
    expect(isVimeoFinishMessage('{"event":"finish"}')).toBe(true);
    expect(isVimeoFinishMessage({ event: "finish" })).toBe(true);
  });

  it("ignores other events and malformed payloads", () => {
    expect(isVimeoFinishMessage('{"event":"timeupdate"}')).toBe(false);
    expect(isVimeoFinishMessage("not json")).toBe(false);
    expect(isVimeoFinishMessage(null)).toBe(false);
  });
});
