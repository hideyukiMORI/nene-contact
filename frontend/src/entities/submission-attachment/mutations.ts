import { useMutation, useQueryClient, type UseMutationResult } from '@tanstack/react-query';
import { apiClient } from '@/shared/api/client';
import type { AppError } from '@/shared/api/errors';
import { auditEventKeys } from '@/entities/audit-event/query-keys';
import type { SubmissionAttachment } from '@/entities/submission-attachment/model';

/**
 * GET /admin/submissions/{id}/attachments/{attachmentId} — downloads one attachment's bytes
 * (PII access, audited server-side as `attachment.viewed`). Triggers a browser download from
 * the returned blob, saved under the filename the visitor uploaded it with.
 *
 * The download leaves a new row in the audit trail, so drop that cache too (#535).
 */
export function useDownloadSubmissionAttachmentMutation(
  submissionId: number,
): UseMutationResult<string, AppError, SubmissionAttachment> {
  const queryClient = useQueryClient();
  return useMutation<string, AppError, SubmissionAttachment>({
    mutationFn: async (attachment): Promise<string> => {
      const { blob, filename } = await apiClient.getBlob(
        `/admin/submissions/${String(submissionId)}/attachments/${String(attachment.id)}`,
      );
      const name =
        attachment.originalFilename !== ''
          ? attachment.originalFilename
          : (filename ?? 'attachment');
      const url = URL.createObjectURL(blob);
      const anchor = document.createElement('a');
      anchor.href = url;
      anchor.download = name;
      document.body.appendChild(anchor);
      anchor.click();
      anchor.remove();
      URL.revokeObjectURL(url);
      return name;
    },
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: auditEventKeys.all });
    },
  });
}
