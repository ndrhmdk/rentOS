export class ListingSearchValidationError extends Error {
  constructor(message = "Bộ lọc tìm kiếm không hợp lệ.") {
    super(message);
    this.name = "ListingSearchValidationError";
  }
}

export type ListingSearchState = {
  ward: string;
  street: string;
  location?: string;
  moveInDate: string;
  minRent: string;
  maxRent: string;
  unitKind: string;
  bedrooms: string;
  bathrooms: string;
  occupants: string;
  amenities: string[];
  pets: string;
  page: number;
};

const ISO_DATE = /^(\d{4})-(\d{2})-(\d{2})$/;

function isIsoDate(value: string): boolean {
  const match = ISO_DATE.exec(value);
  if (!match) return false;
  const year = Number(match[1]);
  const month = Number(match[2]);
  const day = Number(match[3]);
  const date = new Date(Date.UTC(year, month - 1, day));
  return (
    date.getUTCFullYear() === year &&
    date.getUTCMonth() === month - 1 &&
    date.getUTCDate() === day
  );
}

const DISPLAY_DATE = /^(\d{2})\/(\d{2})\/(\d{4})$/;

export function isoToDisplayDate(value: string): string {
  const match = ISO_DATE.exec(value);
  if (!match || !isIsoDate(value)) return "";
  return `${match[3]}/${match[2]}/${match[1]}`;
}

export function displayDateToIso(value: string): string | null {
  const match = DISPLAY_DATE.exec(value);
  if (!match) return null;
  const iso = `${match[3]}-${match[2]}-${match[1]}`;
  return isIsoDate(iso) ? iso : null;
}

function cleanText(value: string | null): string {
  return (value ?? "").trim().replace(/\s+/g, " ");
}

export function readListingSearchParams(
  params: URLSearchParams,
): { state: ListingSearchState; error: string | null } {
  const requestedDate = params.get("move_in_date") ?? "";
  const invalidDate = requestedDate !== "" && !isIsoDate(requestedDate);

  const page = Number(params.get("page") ?? "1");
  const ward = cleanText(params.get("ward"));
  const street = cleanText(params.get("street"));
  const location =
    ward === "" && street === "" ? cleanText(params.get("location")) : "";

  const state: ListingSearchState = {
    ward,
    street,
    moveInDate: invalidDate ? "" : requestedDate,
    minRent: params.get("min_rent") ?? "",
    maxRent: params.get("max_rent") ?? "",
    unitKind: params.get("unit_kind") ?? "",
    bedrooms: params.get("bedrooms") ?? "",
    bathrooms: params.get("bathrooms") ?? "",
    occupants: params.get("occupants") ?? "",
    amenities: [
      ...params.getAll("amenities"),
      ...params.getAll("amenities[]"),
    ].filter((key) => key !== ""),
    pets: params.get("pets") ?? "",
    page: Number.isInteger(page) && page > 0 ? page : 1,
  };

  if (location !== "") {
    state.location = location;
  }

  return { state, error: invalidDate ? "Ngày nhận phòng không hợp lệ." : null };
}

export function parseListingSearchParams(params: URLSearchParams): ListingSearchState {
  const { state, error } = readListingSearchParams(params);
  if (error !== null) throw new ListingSearchValidationError(error);
  return state;
}

export function toListingSearchParams(
  state: ListingSearchState,
): URLSearchParams {
  const params = new URLSearchParams();
  const ward = state.ward.trim().replace(/\s+/g, " ");
  const street = state.street.trim().replace(/\s+/g, " ");
  const location = (state.location ?? "").trim().replace(/\s+/g, " ");
  if (ward !== "") params.set("ward", ward);
  if (street !== "") params.set("street", street);
  if (ward === "" && street === "" && location !== "") {
    params.set("location", location);
  }
  if (state.moveInDate !== "") params.set("move_in_date", state.moveInDate);
  if (state.minRent !== "") params.set("min_rent", state.minRent);
  if (state.maxRent !== "") params.set("max_rent", state.maxRent);
  if (state.unitKind !== "") params.set("unit_kind", state.unitKind);
  if (state.bedrooms !== "") params.set("bedrooms", state.bedrooms);
  if (state.bathrooms !== "") params.set("bathrooms", state.bathrooms);
  if (state.occupants !== "") params.set("occupants", state.occupants);
  if (state.pets !== "") params.set("pets", state.pets);
  for (const amenity of state.amenities) params.append("amenities[]", amenity);
  if (state.page > 1) params.set("page", String(state.page));
  return params;
}

export function clearPlace(params: URLSearchParams): URLSearchParams {
  const next = new URLSearchParams(params);
  next.delete("ward");
  next.delete("street");
  next.delete("location");
  next.set("page", "1");
  return next;
}

/** @deprecated Prefer clearPlace */
export function clearLocation(params: URLSearchParams): URLSearchParams {
  return clearPlace(params);
}
