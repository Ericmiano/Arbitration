import { apiClient } from './client';

export interface ReportsOverview {
  generatedAt: string;
  caseVolumeByMonth: { month: string; count: number }[];
  casesByStatus: { status: string; count: number }[];
  avgResolutionDays: number | null;
  // Ongoing cases whose arbitrator hasn't posted a progress update within
  // CASE_UPDATE_TARGET_DAYS - the Laravel API's replacement for the old
  // date-based "overdue" list (see ReportController::overview).
  needsUpdate: {
    assignmentId: string | number;
    caseId: string | number;
    caseNumber: string;
    arbitratorId: string | number;
    arbitratorName: string;
    lastActivityAt: string;
    daysSinceLastUpdate: number;
  }[];
  arbitratorWorkload: {
    id: string | number;
    fullName: string;
    status: string;
    activeCases: number;
    casesClosedCount: number;
    score: string;
    currentlyAssigned?: boolean;
    idleSince?: string | null;
    idleSinceDays?: number | null;
  }[];
}

export async function getReportsOverview(): Promise<ReportsOverview> {
  const { data } = await apiClient.get('/reports/overview');
  return data;
}
