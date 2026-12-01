import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { AVATAR_MAX_BYTES } from "@/lib/uploads";
import { AvatarUploader } from "./avatar-uploader";

const apiMock = vi.hoisted(() => vi.fn());

vi.mock("next-intl", () => ({
  useTranslations: () => (key: string, values?: Record<string, string>) =>
    values ? `${key}:${Object.values(values).join(",")}` : key,
}));

vi.mock("@/lib/api", () => ({
  api: (...args: unknown[]) => apiMock(...args),
  ensureCsrf: () => Promise.resolve(),
}));

vi.mock("@/lib/tenant", () => ({
  resolveTenant: () => "itneck",
}));

function photoOfSize(size: number): File {
  const file = new File(["x"], "photo.png", { type: "image/png" });
  Object.defineProperty(file, "size", { value: size });
  return file;
}

function selectFile(container: HTMLElement, file: File) {
  const input = container.querySelector('input[type="file"]') as HTMLInputElement;
  fireEvent.change(input, { target: { files: [file] } });
}

describe("AvatarUploader size check", () => {
  afterEach(() => {
    vi.clearAllMocks();
  });

  it("rejects a photo above the avatar limit without calling the API", () => {
    const { container } = render(<AvatarUploader endpoint="/api/v1/auth/avatar" />);

    selectFile(container, photoOfSize(AVATAR_MAX_BYTES + 1));

    expect(apiMock).not.toHaveBeenCalled();
    expect(screen.getByText("tooLarge:2 MB")).toBeTruthy();
  });

  it("uploads a photo that is exactly at the limit", async () => {
    apiMock.mockResolvedValue({ data: { avatar_url: null } });
    const { container } = render(<AvatarUploader endpoint="/api/v1/auth/avatar" />);

    selectFile(container, photoOfSize(AVATAR_MAX_BYTES));

    await waitFor(() => expect(apiMock).toHaveBeenCalledTimes(1));
  });
});
