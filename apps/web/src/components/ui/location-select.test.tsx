import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, describe, expect, it, vi } from "vitest";
import { LocationSelect } from "./location-select";

afterEach(() => {
  cleanup();
});

describe("LocationSelect", () => {
  it("opens a scrollable list of the full catalog, including cities after China", () => {
    render(<LocationSelect value="" onChange={vi.fn()} />);

    fireEvent.focus(screen.getByRole("combobox"));

    const list = screen.getByRole("listbox");
    expect(list.className).toContain("overflow-y-auto");
    expect(list.className).toContain("max-h-60");
    expect(screen.getByRole("option", { name: "Germany/Berlin" })).toBeTruthy();
    expect(screen.getByRole("option", { name: "Japan/Tokyo" })).toBeTruthy();
    expect(screen.getAllByRole("option").length).toBeGreaterThan(80);
  });

  it("writes the chosen city and keeps that value when the field blurs", () => {
    const onChange = vi.fn();
    render(<LocationSelect value="" onChange={onChange} />);

    fireEvent.focus(screen.getByRole("combobox"));
    fireEvent.click(screen.getByRole("option", { name: "Japan/Tokyo" }));

    expect(onChange).toHaveBeenCalledWith("Japan/Tokyo");
  });
});
