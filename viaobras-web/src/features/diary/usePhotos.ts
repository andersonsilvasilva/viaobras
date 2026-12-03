import { useQuery } from '@tanstack/react-query'
import { diaryApi } from './api'

export const usePhotos = (uuid: string) => useQuery({ queryKey: ['diaries', 'photos', uuid], queryFn: () => diaryApi.photos(uuid) })
