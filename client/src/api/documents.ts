import { apiClient } from './client';
import { DocumentSummary } from '../types';

export async function listDocuments(caseId: string): Promise<DocumentSummary[]> {
  const { data } = await apiClient.get('/documents', { params: { caseId } });
  return data;
}

/** The full document register across every case the current user can access. */
export async function listAllDocuments(q?: string): Promise<DocumentSummary[]> {
  const { data } = await apiClient.get('/documents', { params: q ? { q } : undefined });
  return data;
}

export async function uploadDocument(
  caseId: string,
  documentType: string,
  file: File,
  visibility?: string,
): Promise<DocumentSummary> {
  const formData = new FormData();
  formData.append('caseId', caseId);
  formData.append('documentType', documentType);
  if (visibility) formData.append('visibility', visibility);
  formData.append('file', file);

  const { data } = await apiClient.post('/documents', formData, {
    headers: { 'Content-Type': 'multipart/form-data' },
  });
  return data;
}

export async function updateDocumentVisibility(
  publicId: string,
  visibility: 'staff_arbitrator' | 'shared_all_parties' | 'uploader_only',
): Promise<{ publicId: string; visibility: string }> {
  const { data } = await apiClient.patch(`/documents/${publicId}/visibility`, { visibility });
  return data;
}

export function documentDownloadUrl(publicId: string): string {
  const base = apiClient.defaults.baseURL ?? '';
  return `${base}/documents/${publicId}`;
}

/** Replaces a document with a new version in place - the public_id and download link stay the same; the old version is archived (its bytes are kept forever, not deleted - see listDocumentVersions/documentVersionDownloadUrl). */
export async function uploadDocumentVersion(
  publicId: string,
  file: File,
  changeReason?: string,
): Promise<{ publicId: string; fileName: string; version: number }> {
  const formData = new FormData();
  formData.append('file', file);
  if (changeReason) formData.append('changeReason', changeReason);

  const { data } = await apiClient.post(`/documents/${publicId}/versions`, formData, {
    headers: { 'Content-Type': 'multipart/form-data' },
  });
  return data;
}

export interface DocumentVersionSummary {
  version: number;
  fileSize: number;
  checksumSha256: string;
  scanStatus: 'pending' | 'clean' | 'infected' | 'error';
  uploadedBy: string;
  uploadedAt: string;
  changeReason: string | null;
  current: boolean;
}

/** Every version of a document, newest first, including the current one - every version's bytes are kept forever, not just its metadata. */
export async function listDocumentVersions(publicId: string): Promise<DocumentVersionSummary[]> {
  const { data } = await apiClient.get(`/documents/${publicId}/versions`);
  return data;
}

export function documentVersionDownloadUrl(publicId: string, version: number): string {
  const base = apiClient.defaults.baseURL ?? '';
  return `${base}/documents/${publicId}/versions/${version}`;
}
