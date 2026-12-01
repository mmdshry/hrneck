import { fireEvent, render, screen } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import { CSV_IMPORT_MAX_BYTES } from "@/lib/uploads";
import { ImportUploadStep } from "./import-upload-step";

vi.mock("next-intl", () => ({
  useTranslations: () => (key: string, values?: Record<string, string>) =>
    values ? `${key}:${Object.values(values).join(",")}` : key,
}));

function csvOfSize(size: number): File {
  const file = new File(["email\n"], "users.csv", { type: "text/csv" });
  Object.defineProperty(file, "size", { value: size });
  return file;
}

function selectFile(container: HTMLElement, file: File) {
  const input = container.querySelector('input[type="file"]') as HTMLInputElement;
  fireEvent.change(input, { target: { files: [file] } });
}

describe("ImportUploadStep size check", () => {
  it("rejects a CSV above 5 MB and reports nothing selected", () => {
    const onFileChange = vi.fn();
    const { container } = render(
      <ImportUploadStep file={null} onFileChange={onFileChange} busy={false} />,
    );

    selectFile(container, csvOfSize(CSV_IMPORT_MAX_BYTES + 1));

    expect(onFileChange).toHaveBeenLastCalledWith(null);
    expect(screen.getByRole("alert").textContent).toBe("tooLarge:5 MB");
  });

  it("passes a CSV at the limit to the parent and shows no error", () => {
    const onFileChange = vi.fn();
    const { container } = render(
      <ImportUploadStep file={null} onFileChange={onFileChange} busy={false} />,
    );
    const file = csvOfSize(CSV_IMPORT_MAX_BYTES);

    selectFile(container, file);

    expect(onFileChange).toHaveBeenLastCalledWith(file);
    expect(screen.queryByRole("alert")).toBeNull();
  });
});
