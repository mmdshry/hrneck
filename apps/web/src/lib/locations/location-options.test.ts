import { describe, expect, it } from "vitest";
import { MAJOR_CITIES, locationOptions } from "./index";

describe("locationOptions", () => {
  it("returns the full catalog when the query is empty, including cities after China", () => {
    const options = locationOptions("", "");

    expect(options).toEqual([...MAJOR_CITIES]);
    expect(options.length).toBeGreaterThan(80);
    expect(options).toContain("Germany/Berlin");
    expect(options).toContain("Japan/Tokyo");
  });

  it("returns every match instead of a capped slice", () => {
    const expected = MAJOR_CITIES.filter((city) => city.toLowerCase().includes("a"));

    expect(expected.length).toBeGreaterThan(80);
    expect(locationOptions("a", "")).toEqual([...expected]);
  });

  it("keeps a current value that is not in the catalog", () => {
    expect(locationOptions("", "Remote/Other", ["Canada/Toronto"])).toEqual([
      "Remote/Other",
      "Canada/Toronto",
    ]);
  });

  it("filters that custom value along with the catalog", () => {
    expect(locationOptions("remote", "Remote/Other", ["Canada/Toronto"])).toEqual(["Remote/Other"]);
    expect(locationOptions("toronto", "Remote/Other", ["Canada/Toronto"])).toEqual(["Canada/Toronto"]);
  });
});
