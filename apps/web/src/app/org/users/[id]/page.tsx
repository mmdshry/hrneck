import { getTranslations } from "next-intl/server";
import { OrgUserDetailClient } from "./user-detail-client";

export const instant = false;

export async function generateMetadata() {
  const t = await getTranslations("org.users");
  return {
    title: t("title"),
  };
}
export default async function OrgUserDetailPage({
  params,
}: {
  params: Promise<{ id: string }>;
}) {
  const { id } = await params;
  return <OrgUserDetailClient orgUserId={Number(id)} />;
}
